<?php

namespace Tests\Feature;

use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MetaClientTest extends TestCase
{
    private MetaClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->client = new MetaClient('EAAsecrettokenvalue1234567890', 'v25.0');
    }

    public function test_follows_cursor_until_no_next_and_keeps_token_out_of_url(): void
    {
        Http::fakeSequence()
            ->push(['data' => [['id' => '1']], 'paging' => ['cursors' => ['after' => 'A'], 'next' => 'https://graph.facebook.com/?access_token=x']])
            ->push(['data' => [['id' => '2']], 'paging' => ['cursors' => ['after' => 'B']]]);

        $this->assertSame(['1', '2'], array_column(iterator_to_array($this->client->paginate('act_1/ads'), false), 'id'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => ($r['after'] ?? null) === 'A');
        Http::assertSent(fn ($r) => ! str_contains($r->url(), 'EAAsecret') && $r->hasHeader('Authorization', 'Bearer EAAsecrettokenvalue1234567890') && str_starts_with($r->url(), 'https://graph.facebook.com/v25.0/act_1/ads'));
    }

    public function test_shrinks_page_when_meta_says_too_much_data(): void
    {
        Http::fakeSequence()
            ->push(['error' => ['code' => 100, 'error_subcode' => 1487534, 'message' => 'too much']], 400)
            ->push(['data' => [['id' => '1']]]);
        $this->assertCount(1, iterator_to_array($this->client->paginate('act_1/ads', ['limit' => 100]), false));
        Http::assertSent(fn ($r) => (int) $r['limit'] === 50);
    }

    public function test_transient_errors_back_off_then_succeed(): void
    {
        Http::fakeSequence()->push(['error' => ['code' => 2, 'message' => 'down']], 500)->push('', 503)->push(['ok' => 1]);
        $this->assertSame(['ok' => 1], $this->client->get('x'));
        Sleep::assertSleptTimes(2);
    }

    public function test_rate_limit_uses_minutes_from_header_and_pauses_all_calls(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 80000, 'message' => 'limit']], 400, [
            'X-Business-Use-Case-Usage' => json_encode(['123' => [['type' => 'ads_insights', 'call_count' => 100, 'estimated_time_to_regain_access' => 7]]]),
        ])]);
        try {
            $this->client->get('x');
            $this->fail();
        } catch (MetaApiException $e) {
            $this->assertSame(['rate', 420], [$e->type, $e->retryAfter]);
        }
        $this->expectException(MetaApiException::class);
        try {
            $this->client->get('y');
        } finally {
            Http::assertSentCount(1); // التاني اتوقف قبل ما يوصل Meta
            Cache::flush();
        }
    }

    public function test_high_usage_slows_down_before_hitting_the_limit(): void
    {
        Http::fake(['*' => Http::response([], 200, ['X-FB-Ads-Insights-Throttle' => json_encode(['app_id_util_pct' => 10, 'acc_id_util_pct' => 85])])]);
        $this->client->get('x');
        $this->assertSame(60, $this->client->cooldown());
    }

    #[DataProvider('errors')]
    public function test_errors_are_classified(int $code, int $sub, string $type): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => $code, 'error_subcode' => $sub, 'message' => 'm']], 400)]);
        try {
            $this->client->get('x');
            $this->fail();
        } catch (MetaApiException $e) {
            $this->assertSame($type, $e->type);
            $this->assertStringNotContainsString('EAAsecret', $e->getMessage());
        }
        Cache::flush();
    }

    public static function errors(): array
    {
        return [[190, 463, 'auth'], [200, 0, 'permission'], [270, 0, 'permission'], [2635, 0, 'version'], [100, 33, 'invalid'], [4, 1504022, 'rate'], [17, 2446079, 'rate'], [613, 1487742, 'rate'], [80004, 0, 'rate']];
    }
}
