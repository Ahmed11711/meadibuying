<?php

namespace Tests\Feature;

use App\Models\IntegrationSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        $this->token = 'EAA'.str_repeat('Zq7', 20).'9876';
    }

    private function keyFile(): array
    {
        $k = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($k, $pem);

        return ['type' => 'service_account', 'client_email' => 'bot@proj.iam.gserviceaccount.com', 'private_key' => $pem, 'private_key_id' => 'abcdef1234', 'token_uri' => 'https://evil.example/token'];
    }

    public function test_everything_needs_login(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (in_array($route->uri(), ['login', 'up'], true) || str_starts_with($route->uri(), 'storage/')) {
                continue;
            }
            $method = $route->methods()[0];
            $this->call($method, '/'.str_replace(['{entity}', '{id}'], ['x', '1'], $route->uri()))->assertRedirect('/login');
        }
    }

    public function test_login_is_throttled(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
        }
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_meta_token_is_encrypted_masked_and_kept_when_left_blank(): void
    {
        Http::fake(['*' => Http::response(['name' => 'My Account', 'currency' => 'EGP', 'timezone_name' => 'Africa/Cairo', 'data' => []])]);
        $this->actingAs(User::factory()->create());
        $this->post('/settings/meta', ['meta_token' => $this->token, 'meta_account_id' => '1234567', 'meta_api_version' => 'v25.0'])->assertRedirect('/settings');
        $this->assertTrue(session('flash')['ok'], session('flash')['text']);

        $raw = DB::table('integration_settings')->first();
        $this->assertStringNotContainsString($this->token, json_encode($raw));
        $this->assertSame('act_1234567', $raw->meta_account_id);

        $html = $this->get('/settings')->assertOk()->getContent();
        $this->assertStringNotContainsString($this->token, $html);
        $this->assertStringContainsString('9876', $html);

        $this->post('/settings/meta', ['meta_token' => '', 'meta_account_id' => 'act_1234567', 'meta_api_version' => 'v27.0']);
        $s = IntegrationSetting::current();
        $this->assertSame([$this->token, 'v27.0'], [$s->meta_token, $s->meta_api_version]);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v27.0/act_1234567'));
    }

    public function test_bad_input_is_rejected_and_token_not_flashed(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/settings/meta', ['meta_token' => $this->token, 'meta_account_id' => 'act_1/../me', 'meta_api_version' => 'v25.0/x'])
            ->assertSessionHasErrors(['meta_account_id', 'meta_api_version']);
        $this->assertStringNotContainsString($this->token, json_encode(session()->all()));
    }

    public function test_expired_token_gives_a_clear_message(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 190, 'message' => 'Session has expired']], 400)]);
        $this->actingAs(User::factory()->create())->post('/settings/meta', ['meta_token' => $this->token, 'meta_account_id' => 'act_1234567', 'meta_api_version' => 'v25.0']);
        $this->assertFalse(session('flash')['ok']);
        $this->assertStringContainsString('انتهت صلاحيته', session('flash')['text']);
    }

    public function test_google_key_is_encrypted_and_only_talks_to_google(): void
    {
        $key = $this->keyFile();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'https://sheets.googleapis.com/*/values/*' => Http::response(['values' => [['التاريخ', ' اسم العميل ', '', 'السعر']]]),
            'https://sheets.googleapis.com/*' => Http::response(['properties' => ['title' => 'مبيعات'], 'sheets' => [['properties' => ['title' => 'Sales', 'sheetType' => 'GRID']], ['properties' => ['title' => 'Chart', 'sheetType' => 'OBJECT']]]]),
        ]);
        $id = str_repeat('aB3_', 8);
        $this->actingAs(User::factory()->create())->post('/settings/google', [
            'key_file' => UploadedFile::fake()->createWithContent('k.json', json_encode($key)),
            'sheet_url' => "https://docs.google.com/spreadsheets/d/$id/edit",
        ]);
        $this->assertTrue(session('flash')['ok'], session('flash')['text']);
        $this->assertStringNotContainsString('PRIVATE', json_encode(DB::table('integration_settings')->first()));
        $html = $this->get('/settings')->getContent();
        $this->assertStringNotContainsString('PRIVATE KEY', $html);
        $this->assertStringContainsString('bot@proj', $html);
        $this->getJson('/settings/google/info')->assertExactJson(['tabs' => ['Sales']]);
        $this->getJson('/settings/google/info?tab=Sales&row=1')->assertExactJson(['headers' => ['التاريخ', 'اسم العميل', 'السعر']]);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil'));
    }

    public function test_unshared_sheet_tells_which_email_to_share_with(): void
    {
        IntegrationSetting::create(['google_credentials' => $this->keyFile(), 'sheet_id' => 'x']);
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.t']), '*' => Http::response(['error' => ['code' => 403, 'message' => 'denied', 'status' => 'PERMISSION_DENIED']], 403)]);
        // المفتاح هنا فيه token_uri غلط عمداً، فلازم يتوقف قبل ما يوصل لأي حد.
        $s = IntegrationSetting::current();
        $s->update(['google_credentials' => ['token_uri' => 'https://oauth2.googleapis.com/token'] + $s->google_credentials]);
        $this->actingAs(User::factory()->create())->post('/settings/google/test');
        $this->assertStringContainsString('bot@proj.iam.gserviceaccount.com', session('flash')['text']);
    }

    public function test_secrets_never_reach_the_log_file(): void
    {
        $file = storage_path('logs/scrub-test.log');
        @unlink($file);
        config(['logging.channels.scrub' => ['driver' => 'single', 'path' => $file, 'tap' => config('logging.channels.single.tap')]]);
        Log::channel('scrub')->error("boom {$this->token}", ['exception' => new \RuntimeException("url?access_token={$this->token}")]);
        $log = file_get_contents($file);
        @unlink($file);
        $this->assertStringContainsString('boom', $log);
        $this->assertStringNotContainsString($this->token, $log);
    }

    public function test_mapping_requires_all_sales_columns(): void
    {
        $cols = array_fill_keys(['date', 'name', 'phone', 'course', 'price', 'payment', 'source', 'moderator'], 'X');
        $this->actingAs(User::factory()->create());
        $this->post('/settings/mapping', ['sales_tabs' => ['S'], 'header_row' => 1, 'sales_columns' => ['source' => ''] + $cols])->assertSessionHasErrors('sales_columns.source');
        $this->post('/settings/mapping', ['sales_tabs' => ['S'], 'header_row' => 1, 'sales_columns' => $cols])->assertSessionHasNoErrors();
        $this->assertSame('X', IntegrationSetting::current()->sales_columns['phone']);
    }
}
