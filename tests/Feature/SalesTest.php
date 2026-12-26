<?php

namespace Tests\Feature;

use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use App\Models\User;
use App\Services\Sales\CodeMatcher;
use App\Services\Sales\SalesReport;
use App\Services\Sales\SheetSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SalesTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = ['التاريخ', 'الاسم', 'تليفون', 'كورس', 'السعر', 'الدفع', 'المصدر', 'مودريتور', 'تم'];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo('2026-12-20 12:00:00');
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
        IntegrationSetting::create([
            'meta_account_id' => 'act_1', 'meta_account' => ['timezone_name' => 'Africa/Cairo'],
            'google_credentials' => ['type' => 'service_account', 'client_email' => 'b@x.iam.gserviceaccount.com', 'private_key' => $pem, 'private_key_id' => 'k', 'token_uri' => 'https://oauth2.googleapis.com/token'],
            'sheet_id' => 'SHEET', 'sales_tabs' => ['مبيعات'], 'codes_tab' => 'أكواد', 'header_row' => 1,
            'sales_columns' => array_combine(['date', 'name', 'phone', 'course', 'price', 'payment', 'source', 'moderator'], array_slice(self::HEAD, 0, 8)),
            'codes_columns' => ['code' => 'الكود', 'campaign' => 'الحملة', 'adset' => 'المجموعة'],
        ]);
        foreach ([['c1', 'campaign', 'حملة 1'], ['c2', 'campaign', 'حملة 2'], ['s1', 'adset', 'مج 1', 'c1'], ['s2', 'adset', 'مج 2', 'c2']] as $e) {
            MetaEntity::create(['id' => $e[0], 'account_id' => 'act_1', 'level' => $e[1], 'name' => $e[2], 'campaign_id' => $e[3] ?? null, 'effective_status' => 'ACTIVE']);
        }
        foreach ([['a1', 'M15', 1], ['a2', 'ST1', 1], ['a3', 'ST1', 2], ['a4', 'TA03', 1], ['a5', 'X7', 1], ['a6', 'X7', 2]] as [$id, $name, $n]) {
            MetaEntity::create(['id' => $id, 'account_id' => 'act_1', 'level' => 'ad', 'name' => $name, 'campaign_id' => "c$n", 'adset_id' => "s$n", 'effective_status' => 'ACTIVE']);
        }
    }

    private function sheet(array $rows, array $head = self::HEAD): void
    {
        Http::swap(new Factory);
        Http::fake(function ($r) use ($rows, $head) {
            $url = rawurldecode($r->url());

            return match (true) {
                str_contains($url, 'oauth2') => Http::response(['access_token' => 'ya29.x']),
                str_contains($url, 'أكواد') => Http::response(['values' => [['الكود', 'الحملة', 'المجموعة'], ['1ST', 'حملة 2', 'مج 2']]]),
                default => Http::response(['values' => [$head, ...$rows]]),
            };
        });
    }

    private function row(string $phone, string $payment, string $source, $price = 1000, $date = 46376): array
    {
        return [$date, 'فلان', $phone, 'كورس', $price, $payment, $source, 'منى', false];
    }

    public function test_import_matching_and_money_rules(): void
    {
        $this->sheet([
            $this->row('01000000001', 'كامل', '15M'),
            $this->row('01000000002', 'طيسقت', 'M15', 400),
            $this->row('01000000002', 'تكملة قسط', 'M15', 600),
            ['', '', '', '', '', '', '', '', false],              // checkbox بس
            $this->row('01000000003', 'كامل', '1ST'),              // اسمين، وتاب الأكواد يحدد
            $this->row('01000000004', 'كامل', 'X7'),               // اسمين ومفيش تلميح
            $this->row('01000000005', 'كامل', 'TA3'),              // فرق صفر: اقتراح بس
            $this->row('01000000006', 'كامل', ''),                 // من غير كود
            $this->row('01000000007', 'كامل', 'M15', ''),          // سعر ناقص
            $this->row('01000000001', 'كامل', 'M15'),              // مكرر مع صف 2
        ]);
        $r = app(SheetSync::class)->run();
        $this->assertSame([true, 9], [$r['ok'], $r['rows']], (string) $r['error']);

        $raw = json_encode(DB::table('sales')->get(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('فلان', $raw);
        $this->assertStringNotContainsString('1000000001', $raw);

        $rep = (new SalesReport)->build('act_1', '2026-12-14', '2026-12-20');
        $codes = collect($rep['codes'])->keyBy('key');
        $this->assertSame(['auto', 'a1', 4, 1, 3000.0], [$codes['M15']['status'], $codes['M15']['ad']['id'], $codes['M15']['orders'], $codes['M15']['installments'], $codes['M15']['collected']]);
        $this->assertSame(['auto', 'a3'], [$codes['ST1']['status'], $codes['ST1']['ad']['id']]);
        $this->assertSame(['ambiguous', 2], [$codes['X7']['status'], count($codes['X7']['candidates'])]);
        $this->assertSame(['none', 'a4'], [$codes['TA3']['status'], $codes['TA3']['candidates'][0]['id']]);
        $this->assertEquals([8, 1, 1, 600], [$rep['totals']['orders'], $rep['totals']['installments'], $rep['totals']['completions'], $rep['totals']['completions_money']]);
        $this->assertSame([2, 1, 1, 1], [$rep['needs_link'], $rep['no_code']['count'], $rep['incomplete']['count'], $rep['duplicates']['count']]);
        $this->assertSame([11, 2], [$rep['duplicates']['rows'][0]['row_number'], $rep['duplicates']['rows'][0]['duplicate_of']]);

        // نفس الأرقام على مستوى الحملة، وبرة الفترة مفيش
        $this->assertSame(4, (new CodeMatcher('act_1'))->totals('campaign', '2026-12-14', '2026-12-20')['c1']['orders']);
        $this->assertSame([], (new CodeMatcher('act_1'))->totals('ad', '2026-12-01', '2026-12-02'));
    }

    public function test_manual_link_survives_refresh_and_can_be_undone(): void
    {
        $this->sheet([$this->row('01000000004', 'كامل', 'X7')]);
        $this->actingAs(User::factory()->create());
        $this->post('/sales/refresh')->assertRedirect();
        $this->assertTrue(session('flash')['ok']);
        $this->post('/sales/link', ['key' => 'X7', 'action' => 'link', 'ad_id' => 'a6'])->assertRedirect();
        $this->post('/sales/refresh');
        $this->assertSame(['manual', 'a6'], array_slice(array_values((new CodeMatcher('act_1'))->match('X7')), 0, 2));
        $this->post('/sales/link', ['key' => 'X7', 'action' => 'ignore']);
        $this->assertSame('ignored', (new CodeMatcher('act_1'))->match('X7')['status']);
        $this->post('/sales/link', ['key' => 'X7', 'action' => 'clear']);
        $this->assertSame('ambiguous', (new CodeMatcher('act_1'))->match('X7')['status']);
        $this->post('/sales/link', ['key' => 'X7', 'action' => 'link', 'ad_id' => 'c1'])->assertStatus(422); // مش إعلان
        $this->get('/sales')->assertOk();
        $this->get('/?level=ad')->assertOk();
    }

    public function test_refresh_mirrors_edits_and_failure_keeps_old_rows(): void
    {
        $this->sheet([$this->row('01000000001', 'كامل', 'M15'), $this->row('01000000002', 'كامل', 'M15')]);
        app(SheetSync::class)->run();
        $this->sheet([$this->row('01000000001', 'كامل', 'M15')]);
        app(SheetSync::class)->run();
        $this->assertSame(1, DB::table('sales')->count());

        $this->sheet([], ['التاريخ', 'اسم جديد']);
        $r = app(SheetSync::class)->run();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('الاسم', $r['error']);
        $this->assertSame(1, DB::table('sales')->count());
    }
}
