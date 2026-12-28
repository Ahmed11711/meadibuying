<?php

namespace Tests\Feature;

use App\Jobs\FetchPeriod;
use App\Jobs\RunSyncStep;
use App\Models\InsightPeriod;
use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use App\Models\SyncRun;
use App\Models\User;
use App\Services\Dashboard\AdsReport;
use App\Services\Meta\MetaSync;
use App\Services\Meta\SyncPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class MetaSyncTest extends TestCase
{
    use RefreshDatabase;

    private IntegrationSetting $s;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        $this->travelTo('2026-12-20 12:00:00');
        $this->s = IntegrationSetting::create(['meta_token' => 'EAA'.str_repeat('k', 40), 'meta_account_id' => 'act_1', 'meta_account' => ['currency' => 'EGP', 'timezone_name' => 'Africa/Cairo']]);
    }

    private function insight(string $id, string $date, array $extra = []): array
    {
        return ['campaign_id' => 'c1', 'adset_id' => 's1', 'ad_id' => $id, 'ad_name' => "ad $id", 'date_start' => $date, 'date_stop' => $date, 'spend' => '10.50', 'impressions' => '100', 'reach' => '80', 'inline_link_clicks' => '5'] + $extra;
    }

    public function test_structure_stores_budget_in_pounds_and_daily_snapshot(): void
    {
        Http::fake(['*/act_1/adsets*' => Http::response(['data' => [[
            'id' => 's1', 'name' => 'Set', 'campaign_id' => 'c1', 'effective_status' => 'ACTIVE', 'daily_budget' => '15000', 'lifetime_budget' => '0',
            'start_time' => '2026-12-01T10:00:00+0200', 'targeting' => ['age_min' => 20],
        ]]])]);
        (new MetaSync($this->s))->structure('adset', false);
        (new MetaSync($this->s))->structure('adset', false);

        $e = MetaEntity::sole();
        $this->assertSame([150.0, null, 20], [$e->daily_budget, $e->lifetime_budget, $e->targeting['age_min']]);
        $this->assertSame('2026-12-01 08:00:00', $e->start_time->toDateTimeString());
        $this->assertSame(1, DB::table('entity_snapshots')->where('date', '2026-12-20')->count());
    }

    public function test_unset_or_out_of_range_dates_do_not_break_the_sync(): void
    {
        $row = fn ($id, $start, $stop) => ['id' => $id, 'name' => $id, 'effective_status' => 'ACTIVE', 'start_time' => $start, 'stop_time' => $stop, 'created_time' => '2026-12-01T10:00:00+0200'];
        Http::fake(['*' => Http::response(['data' => [
            $row('epoch', '1970-01-01T01:59:59+0200', '1970-01-01T02:00:00+0200'),
            $row('far', '2026-12-05T10:00:00+0200', '2099-01-01T00:00:00+0200'),
            // 00:30 يوم 24 أبريل 2026 مش موجودة بتوقيت القاهرة (بداية الصيفي)
            $row('dst', '2026-04-24T00:30:00+0000', null),
        ]])]);
        (new MetaSync($this->s))->structure('campaign', false);

        $this->assertSame('2026-12-01 08:00:00', MetaEntity::find('epoch')->start_time->toDateTimeString());
        $this->assertNull(MetaEntity::find('epoch')->end_time);
        $this->assertNull(MetaEntity::find('far')->end_time);
        $this->assertSame('2026-04-24 00:30:00', MetaEntity::find('dst')->start_time->toDateTimeString());
    }

    public function test_only_full_structure_sync_marks_missing_as_deleted(): void
    {
        MetaEntity::create(['id' => 'old', 'account_id' => 'act_1', 'level' => 'ad', 'name' => 'x', 'effective_status' => 'ACTIVE', 'synced_at' => now()->subDay()]);
        Http::fake(['*' => Http::response(['data' => []])]);
        (new MetaSync($this->s))->structure('ad', false);
        $this->assertSame('ACTIVE', MetaEntity::find('old')->effective_status);
        (new MetaSync($this->s))->structure('ad', true);
        $this->assertSame('DELETED', MetaEntity::find('old')->effective_status);
    }

    public function test_insights_are_idempotent_and_include_deleted_ads(): void
    {
        Http::fake(['*/insights*' => Http::response(['data' => [$this->insight('a1', '2026-12-19'), $this->insight('a1', '2026-12-20')]])]);
        $sync = new MetaSync($this->s);
        $sync->insights('ad', '2026-12-19', '2026-12-20');
        $sync->insights('ad', '2026-12-19', '2026-12-20');

        $this->assertSame(2, DB::table('insights_daily')->count());
        $this->assertEquals(21.0, DB::table('insights_daily')->sum('spend'));
        $this->assertSame('ad a1', MetaEntity::find('a1')->name);
        Http::assertSent(fn ($r) => str_contains($r['filtering'], 'DELETED') && json_decode($r['time_range'], true) === ['since' => '2026-12-19', 'until' => '2026-12-20'] && (int) $r['time_increment'] === 1);
    }

    public function test_too_much_data_splits_the_date_range(): void
    {
        Http::fake(function ($r) {
            $t = json_decode($r['time_range'], true);

            return $t['since'] !== $t['until']
                ? Http::response(['error' => ['code' => 100, 'error_subcode' => 1487534, 'message' => 'x']], 400)
                : Http::response(['data' => [$this->insight('a1', $t['since'])]]);
        });
        (new MetaSync($this->s))->insights('ad', '2026-12-18', '2026-12-20');
        $this->assertSame(['2026-12-18', '2026-12-19', '2026-12-20'], DB::table('insights_daily')->orderBy('date')->pluck('date')->map(fn ($d) => substr($d, 0, 10))->all());
    }

    public function test_plan_covers_every_day_once(): void
    {
        $steps = app(SyncPlanner::class)->steps('nightly', CarbonImmutable::parse('2026-12-20'));
        $days = [];
        foreach ($steps as $s) {
            if ($s[0] === 'insights' && $s[1] === 'ad') {
                for ($d = CarbonImmutable::parse($s[2]); $d->lte($s[3]); $d = $d->addDay()) {
                    $days[] = $d->toDateString();
                }
            }
        }
        $this->assertCount(28, $days);
        $this->assertCount(28, array_unique($days));
        $this->assertSame(['2026-11-23', '2026-12-20'], [min($days), max($days)]);
    }

    public function test_second_click_reuses_the_running_sync(): void
    {
        Queue::fake();
        $a = app(SyncPlanner::class)->start('manual');
        $b = app(SyncPlanner::class)->start('hourly');
        $this->assertSame($a->id, $b->id);
        $this->assertSame('backfill', $a->kind); // أول مزامنة بتجيب التاريخ
        Queue::assertPushed(RunSyncStep::class, 1);
    }

    public function test_rate_limit_waits_and_resumes_from_the_same_step(): void
    {
        Queue::fake();
        $run = SyncRun::create(['account_id' => 'act_1', 'kind' => 'hourly', 'steps' => [['account'], ['structure', 'ad', false]], 'cursor' => 1]);
        Http::fake(['*' => Http::sequence()->push(['error' => ['code' => 17, 'message' => 'x']], 400)->push(['data' => []])]);
        (new RunSyncStep($run->id, 1))->handle();
        $run->refresh();
        $this->assertSame(['waiting', 1, 1], [$run->status, $run->cursor, $run->attempts]);
        Queue::assertPushed(RunSyncStep::class, fn ($j) => $j->step === 1 && $j->delay === 300);

        $this->travel(6)->minutes();
        (new RunSyncStep($run->id, 1))->handle();
        $this->assertSame('done', $run->refresh()->status);
    }

    public function test_breakdown_error_is_a_warning_but_bad_token_stops(): void
    {
        $steps = [['breakdown', 'region', '2026-12-20', '2026-12-20'], ['account']];
        $run = SyncRun::create(['account_id' => 'act_1', 'kind' => 'hourly', 'steps' => $steps]);
        Http::fake(['*/insights*' => Http::response(['error' => ['code' => 100, 'message' => 'bad']], 400), '*' => Http::response(['name' => 'A', 'currency' => 'EGP', 'timezone_name' => 'Africa/Cairo'])]);
        RunSyncStep::dispatchSync($run->id, 0);
        $this->assertSame('partial', $run->refresh()->status);

        $run = SyncRun::create(['account_id' => 'act_1', 'kind' => 'hourly', 'steps' => [['structure', 'ad', false], ['account']]]);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['error' => ['code' => 190, 'message' => 'expired']], 400)]);
        RunSyncStep::dispatchSync($run->id, 0);
        $this->assertSame(['failed', 0], [$run->refresh()->status, $run->cursor]);
    }

    public function test_failure_shows_its_time_and_reason_and_hides_during_a_new_sync(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $run = SyncRun::create(['account_id' => 'act_1', 'kind' => 'hourly', 'steps' => [['account']], 'status' => 'running']);
        $sql = new QueryException('mysql', "insert into x values ('اسم حملة')", [], new \PDOException('SQLSTATE[22007] bad access_token=EAAabcdefghijklmnopqrstu'));
        (new RunSyncStep($run->id, 0))->failed($sql);
        $error = $run->refresh()->error;
        $this->assertStringContainsString('SQLSTATE[22007]', $error);
        $this->assertStringNotContainsString('EAAabc', $error);
        $this->assertStringNotContainsString('اسم حملة', $error);
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('sync.error', $error)->where('sync.error_at', $run->finished_at->toIso8601String()));

        SyncRun::create(['account_id' => 'act_1', 'kind' => 'hourly', 'steps' => [['account']]]);
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('sync.error', null)->has('sync.active.status'));
    }

    public function test_warns_when_no_worker_is_running(): void
    {
        config(['queue.default' => 'database']);
        $this->actingAs(User::factory()->create());
        $run = app(SyncPlanner::class)->start('manual');
        $is = fn ($v) => $this->get('/')->assertInertia(fn (Page $p) => $p->where('sync.worker', $v));
        $is(null);
        $this->travel(2)->minutes();
        $is('idle');
        DB::table('jobs')->limit(1)->update(['reserved_at' => now()->timestamp]); // worker مسكه
        $run->update(['status' => 'running']);
        $is(null);
        $this->travel(6)->minutes();
        $is('slow');
    }

    /** الـ worker اتقفل وهو ماسك الطلب: بيفضل محجوز لحد retry_after وبعدها worker جديد بيمسكه تاني. */
    private function killWorkerDuringJob(): void
    {
        $this->assertNotNull(Queue::connection('database')->pop());
        $this->travel(config('queue.connections.database.retry_after') + 1)->seconds();
    }

    private function pendingPeriod(): InsightPeriod
    {
        config(['queue.default' => 'database']);
        $period = InsightPeriod::create(['account_id' => 'act_1', 'level' => 'ad', 'since' => '2026-12-01', 'until' => '2026-12-20', 'status' => 'pending', 'requested_at' => now()]);
        FetchPeriod::dispatch($period->id);

        return $period;
    }

    public function test_period_is_fetched_after_the_worker_was_killed_once(): void
    {
        Http::fake(['*' => Http::response(['data' => [['ad_id' => 'a1', 'reach' => '900', 'frequency' => '2.22']]])]);
        $period = $this->pendingPeriod();
        $this->killWorkerDuringJob();
        $this->artisan('queue:work', ['--once' => true]);

        $this->assertSame(['ready', null], [$period->refresh()->status, $period->error]);
        $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
    }

    public function test_period_killed_twice_fails_with_the_reason(): void
    {
        $period = $this->pendingPeriod();
        $this->killWorkerDuringJob();
        $this->killWorkerDuringJob();
        $this->artisan('queue:work', ['--once' => true]);

        $this->assertSame('failed', $period->refresh()->status);
        $this->assertStringContainsString('queue:work', $period->error);
    }

    public function test_late_period_failure_does_not_hide_fetched_numbers(): void
    {
        $period = InsightPeriod::create(['account_id' => 'act_1', 'level' => 'ad', 'since' => '2026-12-01', 'until' => '2026-12-20', 'status' => 'ready']);
        (new FetchPeriod($period->id))->failed(new \RuntimeException('x'));
        $this->assertSame('ready', $period->refresh()->status);
    }

    public function test_report_sums_days_but_takes_reach_from_the_period(): void
    {
        Queue::fake();
        foreach (['c1' => 'campaign', 's1' => 'adset', 'a1' => 'ad'] as $id => $level) {
            MetaEntity::create(['id' => $id, 'account_id' => 'act_1', 'level' => $level, 'name' => $id, 'effective_status' => 'ACTIVE', 'daily_budget' => $level === 'campaign' ? 500 : null] + ($level === 'ad' ? ['campaign_id' => 'c1', 'adset_id' => 's1'] : ($level === 'adset' ? ['campaign_id' => 'c1'] : [])));
        }
        foreach (['2026-12-19' => 400, '2026-12-20' => null] as $date => $v3) {
            DB::table('insights_daily')->insert(['account_id' => 'act_1', 'level' => 'ad', 'entity_id' => 'a1', 'date' => $date, 'spend' => 50, 'impressions' => 1000, 'link_clicks' => 20, 'reach' => 700, 'video_3s' => $v3]);
        }
        $report = new AdsReport($this->s);
        $row = $report->rows('ad', '2026-12-19', '2026-12-20')['rows'][0];
        $this->assertSame([100.0, 2000, null, 50.0, 2.0, 400], [$row['spend'], $row['impressions'], $row['reach'], $row['cpm'], $row['link_ctr'], $row['video_3s']]);
        $this->assertSame(['amount' => 500.0, 'type' => 'daily', 'from' => 'campaign'], $row['budget']);

        Http::fake(['*' => Http::response(['data' => [['ad_id' => 'a1', 'reach' => '900', 'frequency' => '2.22']]])]);
        (new MetaSync($this->s))->period(InsightPeriod::where('level', 'ad')->sole());
        $row = $report->rows('ad', '2026-12-19', '2026-12-20')['rows'][0];
        $this->assertSame([900, 2.22], [$row['reach'], $row['frequency']]);

        $one = $report->rows('ad', '2026-12-19', '2026-12-19')['rows'][0];
        $this->assertSame(700, $one['reach']); // يوم واحد: رقم اليوم نفسه
    }

    public function test_pages_render_with_demo_data(): void
    {
        IntegrationSetting::query()->delete();
        $this->artisan('demo:seed')->assertSuccessful();
        $user = User::factory()->create();
        foreach (['campaign', 'adset', 'ad'] as $level) {
            $this->actingAs($user)->get("/?level=$level")->assertOk();
        }
        $this->get('/sales')->assertOk();
        $ad = MetaEntity::where('level', 'ad')->first();
        $this->get("/items/{$ad->id}")->assertOk();
        $this->artisan('demo:seed --clear')->assertSuccessful();
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(0, MetaEntity::count() + DB::table('insights_daily')->count() + DB::table('entity_snapshots')->count());
    }

    public function test_video_extras_are_stored_and_survive_a_rejected_field(): void
    {
        $row = $this->insight('a1', '2026-12-20', [
            'clicks' => '40', 'inline_post_engagement' => '70', 'outbound_clicks' => [['action_type' => 'outbound_click', 'value' => '6']],
            'actions' => [['action_type' => 'post_reaction', 'value' => '12'], ['action_type' => 'post', 'value' => '3']],
            'action_values' => [['action_type' => 'purchase', 'value' => '950.5']],
            'video_30_sec_watched_actions' => [['action_type' => 'video_view', 'value' => '9']],
        ]);
        Http::fake(['*/insights*' => Http::response(['data' => [$row]])]);
        (new MetaSync($this->s))->extras('2026-12-20', '2026-12-20');
        $x = DB::table('ad_extras_daily')->sole();
        $this->assertEquals([40, 70, 6, 12, 3, 0, 950.5, 9, 0], [$x->clicks, $x->post_engagement, $x->outbound_clicks, $x->reactions, $x->shares, $x->comments, $x->purchase_value, $x->video_30s, $x->video_plays]);

        Http::swap(new Factory);
        Http::fake(fn ($r) => str_contains($r['fields'], 'video_30_sec') ? Http::response(['error' => ['code' => 100, 'message' => 'bad field']], 400) : Http::response(['data' => [$row]]));
        (new MetaSync($this->s))->extras('2026-12-20', '2026-12-20');
        $x = DB::table('ad_extras_daily')->sole();
        $this->assertEquals([40, null], [$x->clicks, $x->video_30s]); // مش صفر
    }

    public function test_old_history_gets_video_extras_once(): void
    {
        Queue::fake();
        SyncRun::create(['account_id' => 'act_1', 'kind' => 'backfill', 'steps' => [], 'status' => 'done']);
        $daily = ['account_id' => 'act_1', 'level' => 'ad', 'entity_id' => 'a1', 'date' => '2026-10-01'];
        DB::table('insights_daily')->insert($daily);
        $first = function () {
            $run = app(SyncPlanner::class)->start('hourly');
            $run->update(['status' => 'done']);

            return collect($run->steps)->where('0', 'extras')->min('1');
        };
        $this->assertSame('2026-09-22', $first());
        DB::table('ad_extras_daily')->insert(['account_id' => 'act_1', 'ad_id' => 'a1', 'date' => '2026-10-01']);
        $this->assertSame('2026-12-18', $first());
    }

    public function test_period_keeps_reach_when_rankings_are_rejected(): void
    {
        $period = fn () => InsightPeriod::updateOrCreate(['account_id' => 'act_1', 'level' => 'ad', 'since' => '2026-12-01', 'until' => '2026-12-20'], ['status' => 'pending']);
        Http::fake(['*' => Http::response(['data' => [['ad_id' => 'a1', 'reach' => '900', 'frequency' => '2', 'unique_clicks' => '30', 'quality_ranking' => 'AVERAGE']]])]);
        (new MetaSync($this->s))->period($period());
        $row = DB::table('insight_period_rows')->sole();
        $this->assertEquals([900, 30, 'AVERAGE'], [$row->reach, $row->unique_clicks, $row->quality_ranking]);

        Http::swap(new Factory);
        Http::fake(fn ($r) => str_contains($r['fields'], 'ranking') ? Http::response(['error' => ['code' => 100, 'message' => 'x']], 400) : Http::response(['data' => [['ad_id' => 'a1', 'reach' => '901']]]));
        (new MetaSync($this->s))->period($period());
        $row = DB::table('insight_period_rows')->sole();
        $this->assertEquals([901, null], [$row->reach, $row->quality_ranking]);
    }
}
