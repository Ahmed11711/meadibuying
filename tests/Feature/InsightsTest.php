<?php

namespace Tests\Feature;

use App\Models\MetaEntity;
use App\Models\User;
use App\Services\Dashboard\VideoReport;
use App\Services\Sales\Normalizer;
use App\Services\Sales\TeamReport;
use App\Support\Prefs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class InsightsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->artisan('demo:seed');
        $this->actingAs($this->user = User::factory()->create());
    }

    private function sale(array $x): void
    {
        DB::table('sales')->insert($x + ['tab' => 't', 'row_number' => 1, 'date' => '2026-12-01', 'name' => Crypt::encryptString('n'), 'phone' => Crypt::encryptString('2010'), 'phone_key' => 'p1', 'course' => 'كورس أ', 'price' => 400, 'payment' => 'x', 'payment_type' => 'full', 'source' => null, 'code_key' => null, 'moderator' => 'منى']);
    }

    public function test_pages_open_and_decision_needs_a_target(): void
    {
        $this->get('/?level=ad')->assertInertia(fn (Page $p) => $p->component('Ads', false)->where('hasTarget', false)->where('report.rows.0.decision', null));
        $this->post('/settings/rules', ['target_cpa' => 300, 'min_spend' => null] + Prefs::RULES)->assertSessionHasNoErrors();
        $this->get('/?level=ad')->assertInertia(fn (Page $p) => $p->where('hasTarget', true)
            ->where('report.rows', fn ($rows) => collect($rows)->contains(fn ($r) => $r['decision'] !== null) && collect($rows)->where('status', '!=', 'ACTIVE')->every(fn ($r) => $r['decision'] === null)));
        $ids = MetaEntity::where('level', 'ad')->limit(2)->pluck('id')->reverse()->values();
        $this->get('/compare?ids='.$ids->join(','))->assertInertia(fn (Page $p) => $p->where('report.rows.0.id', $ids[0])->where('report.rows.1.id', $ids[1]));
        $this->get('/alerts')->assertInertia(fn (Page $p) => $p->where('alerts', fn ($a) => collect($a)->contains('type', 'rejected')));
        $this->get('/team')->assertOk();
        $this->post('/settings/rules', ['stop_pct' => 50] + Prefs::RULES)->assertSessionHasErrors('stop_pct');
    }

    public function test_course_filter_keeps_only_ads_that_sold_it(): void
    {
        DB::table('sales')->delete();
        $today = now('Africa/Cairo')->toDateString();
        $this->sale(['course' => 'كورس أ', 'source' => 'M15', 'code_key' => 'M15', 'date' => $today]);
        $this->sale(['course' => 'كورس ا', 'source' => 'M15', 'code_key' => 'M15', 'date' => $today]);
        $this->sale(['course' => 'تاني', 'source' => 'ST1', 'code_key' => 'ST1', 'date' => $today]);
        $this->get('/?level=ad&course='.urlencode(Normalizer::text('كورس أ')))->assertInertia(fn (Page $p) => $p->has('courses', 2)
            ->has('report.rows', 1)->where('report.rows.0.name', 'M15')->where('report.rows.0.orders', 2)->where('report.rows.0.decision', null));
    }

    public function test_remaining_installments(): void
    {
        DB::table('sales')->delete();
        $this->sale(['payment_type' => 'installment', 'price' => 400]);
        $this->sale(['payment_type' => 'installment_payment', 'price' => 300, 'course' => 'كورس ا', 'date' => '2026-12-10']);
        $this->sale(['phone_key' => 'p2', 'payment_type' => 'installment', 'price' => 1000]);  // خلّص
        $this->sale(['phone_key' => 'p3', 'price' => 1000]);                                   // كامل
        $r = fn () => (new TeamReport)->build('2026-12-01', '2026-12-31');
        $this->assertSame([2, []], [$r()['remaining']['unknown'], $r()['remaining']['rows']]);
        $this->assertSame(1000.0, $r()['course_prices'][0]['suggested']);

        $this->post('/team/prices', ['prices' => [Normalizer::text('كورس أ') => 1000]])->assertSessionHasNoErrors();
        $this->assertSame([1, 300.0, '2026-12-10', 0], [count($r()['remaining']['rows']), $r()['remaining']['total'], $r()['remaining']['rows'][0]['last'], $r()['remaining']['unknown']]);
        // تكملة القسط مش أوردر، بس في المحصل
        $this->assertSame([3, 1, 2700.0], [$r()['courses'][0]['orders'], $r()['courses'][0]['completions'], $r()['courses'][0]['collected']]);
    }

    public function test_views_tags_and_notes_belong_to_their_owner(): void
    {
        $config = ['columns' => ['spend', 'roas'], 'sort' => ['key' => 'roas', 'dir' => -1], 'status' => ''];
        $this->post('/views', ['name' => 'بتاعي', 'config' => $config])->assertSessionHasNoErrors();
        $this->post('/views', ['name' => 'بتاعي', 'config' => ['columns' => ['spend']] + $config]);
        $this->get('/')->assertInertia(fn (Page $p) => $p->has('views', 1)->where('views.0.config.columns', ['spend']));

        $ad = MetaEntity::where('level', 'ad')->value('id');
        $this->post("/items/$ad/tags", ['tags' => ['hook' => 'سؤال', 'offer' => '', 'format' => 'موشن']])->assertSessionHasNoErrors();
        $this->post("/items/$ad/tags", ['tags' => ['hook' => '']]);
        $this->assertSame(['format' => 'موشن'], DB::table('ad_tags')->where('ad_id', $ad)->pluck('value', 'kind')->all());
        $this->post("/items/$ad/notes", ['date' => '2026-12-20', 'body' => 'زودت الميزانية'])->assertSessionHasNoErrors();
        $this->get("/items/$ad")->assertInertia(fn (Page $p) => $p->where('data.notes.0.body', 'زودت الميزانية')->where('data.notes.0.mine', true)->has('data.funnel.steps'));

        $this->actingAs(User::factory()->create());
        $this->delete('/views/'.DB::table('saved_views')->value('id'));
        $this->delete('/notes/'.DB::table('ad_notes')->value('id'));
        $this->assertSame([1, 1], [DB::table('saved_views')->count(), DB::table('ad_notes')->count()]);
        $this->get('/')->assertInertia(fn (Page $p) => $p->has('views', 0));
    }

    public function test_explain_uses_same_type_or_selected_ads(): void
    {
        $ads = MetaEntity::where('level', 'ad')->pluck('id', 'name');
        $r = $this->getJson("/items/{$ads['M15']}/explain")->assertOk()->json();
        $this->assertContains($r['verdict'], ['success', 'fail', 'mixed', 'early']);
        $this->assertGreaterThan(1, $r['peers']);
        $this->getJson("/items/{$ads['M15']}/explain?against={$ads['M15']},{$ads['ST1']}")->assertJson(['peers' => 1, 'selected' => true]);
        $this->getJson('/items/'.MetaEntity::where('level', 'campaign')->value('id').'/explain')->assertNotFound();
        auth()->logout();
        $this->getJson("/items/{$ads['M15']}/explain")->assertUnauthorized();
    }

    public function test_report_totals_match_ads_and_sheet(): void
    {
        DB::table('sales')->delete();
        $today = now('Africa/Cairo')->toDateString();
        $x = ['date' => $today, 'source' => 'M15', 'code_key' => 'M15'];
        $this->sale(['price' => 1000] + $x);
        $this->sale(['price' => 400, 'payment_type' => 'installment'] + $x);
        $this->sale(['price' => 300, 'payment_type' => 'installment_payment'] + $x);
        $this->sale(['price' => 500, 'date' => $today]); // من غير كود

        $this->get("/reports?since=$today&until=$today")->assertInertia(function (Page $p) {
            $r = $p->component('Reports', false)->toArray()['props']['report'];
            $this->assertEquals([2, 1700], [$r['totals']['orders'], $r['totals']['collected']]);
            $this->assertEquals([3, 2200, 1, 300], [$r['sheet']['orders'], $r['sheet']['collected'], $r['sheet']['completions'], $r['sheet']['completions_money']]);
            $this->assertSame('M15', $r['ads'][0]['name']);
            $this->assertEqualsWithDelta(array_sum(array_column($r['ads'], 'spend')), $r['daily'][0]['spend'], 0.01);
            $this->assertEqualsWithDelta($r['totals']['spend'], array_sum(array_column($r['campaigns'], 'spend')), 0.01);
            $this->assertNotNull($r['previous']['totals']);
        });
        // فترة قبلها مش متسجلة: من غير مقارنة مضللة
        $this->get('/reports?since='.now()->subDays(300)->toDateString()."&until=$today")->assertInertia(fn (Page $p) => $p->where('report.previous.totals', null));
        $this->get('/reports')->assertInertia(fn (Page $p) => $p->has('presets', 4)->where('filters.until', $today)->where('presets.0.since', $p->toArray()['props']['filters']['since']));
    }

    public function test_videos_merge_ads_of_the_same_video_and_show_profit(): void
    {
        DB::table('sales')->delete();
        $today = now('Africa/Cairo')->toDateString();
        $ads = MetaEntity::where('level', 'ad')->get()->keyBy('name');
        $ads['ST1']->update(['creative' => $ads['M15']->creative]);
        $this->sale(['price' => 90000, 'source' => 'M15', 'code_key' => 'M15', 'date' => $today]);
        $this->sale(['price' => 5000, 'source' => 'ST1', 'code_key' => 'ST1', 'date' => $today]);
        $since = now('Africa/Cairo')->subDays(6)->toDateString();
        $load = fn () => $this->get("/videos?since=$since&until=$today")->assertOk()->inertiaProps('report');
        $find = fn ($r, $name) => collect($r['rows'])->first(fn ($v) => in_array($name, array_column($v['ads'], 'name'), true));

        $r = $load();
        $v = $find($r, 'M15');
        $sum = fn ($c) => DB::table('insights_daily')->whereIn('entity_id', [$ads['M15']->id, $ads['ST1']->id])->whereBetween('date', [$since, $today])->sum($c);
        $this->assertNull($find($r, 'A02 صورة'));
        $this->assertCount(2, $v['ads']);
        $this->assertEquals([$sum('video_3s'), $sum('thruplays'), 2, 95000], [$v['video_3s'], $v['thruplays'], $v['orders'], $v['collected']]);
        $this->assertEqualsWithDelta(95000 - $sum('spend'), $v['profit'], 0.01);
        $this->assertEqualsWithDelta(95000 / $sum('spend'), $v['roas'], 0.0001);
        $this->assertEqualsWithDelta($sum('link_clicks') * 100 / $sum('impressions'), $v['link_ctr'], 0.0001);
        $this->assertSame(['win', null], [$v['result'], $v['avg_watch']]);
        $this->assertSame(['loss', 0], [$find($r, 'M16')['result'], $r['unattributed']]);

        // أوردر من غير كود: مينفعش نقول على M16 خسران
        $this->sale(['date' => $today]);
        $r = $load();
        $this->assertSame([1, 'unknown', null, null], [$r['unattributed'], $find($r, 'M16')['result'], $find($r, 'M16')['profit'], $find($r, 'M16')['segment']]);
        $this->assertSame('win', $find($r, 'M15')['result']);
    }

    public function test_video_segments_compare_with_the_average(): void
    {
        $v = fn ($views, $orders, $result = 'win') => ['video_3s' => $views, 'orders' => $orders, 'result' => $result];
        $rows = VideoReport::segment([$v(900, 5), $v(900, 0), $v(100, 5), $v(100, 0), $v(900, 0, 'unknown'), $v(0, 0, 'idle')]);
        $this->assertSame(['HH', 'HL', 'LH', 'LL', null, null], array_column($rows, 'segment'));
    }

    public function test_video_filters_by_campaign_and_audience_slice(): void
    {
        $today = now('Africa/Cairo')->toDateString();
        $ad = MetaEntity::where('name', 'M15')->first();
        $load = fn ($q) => $this->get("/videos?since=$today&until=$today&".http_build_query($q))->assertOk()->inertiaProps('report');

        $rows = $load(['campaign' => $ad->campaign_id])['rows'];
        $this->assertSame([$ad->campaign_id], collect($rows)->pluck('campaign.id')->unique()->all());

        // الشريحة بتغير الأرقام، والمبيعات والمؤشرات اللي مش متقسمة بتفضى
        $ig = DB::table('insight_breakdowns')->where('ad_id', $ad->id)->where('date', $today)->where('kind', 'placement')->where('key1', 'instagram')->sum('video_3s');
        $v = collect($load(['slice' => 'placement|instagram|*'])['rows'])->firstWhere('id', $ad->id);
        $this->assertEquals([$ig, 'slice', null, null, null, null], [$v['video_3s'], $v['result'], $v['orders'], $v['roas'], $v['video_p25'], $v['clicks']]);
        $women = collect($load(['slice' => 'age_gender|*|female'])['rows'])->firstWhere('id', $ad->id);
        $this->assertEquals(DB::table('insight_breakdowns')->where('ad_id', $ad->id)->where('date', $today)->where('key2', 'female')->sum('impressions'), $women['impressions']);
        $this->get('/videos?slice=x')->assertSessionHasErrors('slice');
    }

    public function test_video_extras_are_hidden_until_every_day_is_synced(): void
    {
        [$since, $today] = [now('Africa/Cairo')->subDays(2)->toDateString(), now('Africa/Cairo')->toDateString()];
        $ad = MetaEntity::where('name', 'M15')->value('id');
        $load = fn () => $this->get("/videos?since=$since&until=$today")->inertiaProps('report');
        $sum = DB::table('ad_extras_daily')->where('ad_id', $ad)->whereBetween('date', [$since, $today])->sum('clicks');
        $r = $load();
        $this->assertEquals([$sum, false], [collect($r['rows'])->firstWhere('id', $ad)['clicks'], $r['extras_pending']]);

        DB::table('ad_extras_daily')->where('ad_id', $ad)->where('date', $since)->delete();
        $r = $load();
        $this->assertSame([null, true], [collect($r['rows'])->firstWhere('id', $ad)['clicks'], $r['extras_pending']]);
    }
}
