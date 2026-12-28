<?php

namespace App\Console\Commands;

use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use App\Models\SyncRun;
use App\Services\Meta\ExtrasParser;
use App\Services\Sales\Normalizer;
use App\Services\Sales\SheetSync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** بيانات وهمية لتجربة الواجهة قبل ربط الحساب. */
class SeedDemo extends Command
{
    public const ACCOUNT = 'act_000000';

    protected $signature = 'demo:seed {--clear : امسح البيانات التجريبية}';

    protected $description = 'ملء الداشبورد ببيانات تجريبية وهمية';

    public function handle(): int
    {
        $s = IntegrationSetting::current();
        if ($s->meta_token || ($s->meta_account_id && $s->meta_account_id !== self::ACCOUNT)) {
            $this->clear();
            $this->error('فيه حساب حقيقي مربوط، فمش هضيف بيانات وهمية. (أي بيانات تجريبية قديمة اتمسحت)');

            return self::FAILURE;
        }
        $this->clear();
        if ($this->option('clear')) {
            $s->fill(['meta_account_id' => null, 'meta_account' => null])->save();
            $this->info('البيانات التجريبية اتمسحت.');

            return self::SUCCESS;
        }

        mt_srand(7);
        $s->fill(['meta_account_id' => self::ACCOUNT, 'meta_account' => ['name' => 'حساب تجريبي (بيانات وهمية)', 'currency' => 'EGP', 'timezone_name' => 'Africa/Cairo', 'status' => 1]])->save();
        $today = CarbonImmutable::now('Africa/Cairo')->startOfDay();

        $plan = [
            ['كورس الإنجليزي - رسايل واتساب', 'ACTIVE', 600, [
                ['نساء 22-40 القاهرة', 'ACTIVE', ['genders' => [2], 'age_min' => 22, 'age_max' => 40, 'geo_locations' => ['regions' => [['key' => '1', 'name' => 'القاهرة'], ['key' => '2', 'name' => 'الجيزة']]]], ['M15', 'ST1', 'TA03']],
                ['مفتوح مصر', 'ACTIVE', ['age_min' => 18, 'age_max' => 65, 'geo_locations' => ['countries' => ['EG']], 'targeting_automation' => ['advantage_audience' => 1]], ['M16', 'ST2']],
            ]],
            ['كورس المحاسبة - ديسمبر', 'ACTIVE', null, [
                ['خريجين تجارة', 'ACTIVE', ['age_min' => 21, 'age_max' => 35, 'geo_locations' => ['cities' => [['key' => '3', 'name' => 'المنصورة', 'radius' => 25, 'distance_unit' => 'kilometer']]]], ['A01', 'A02 صورة']],
            ]],
            ['كورس الجرافيك - قديمة', 'PAUSED', 250, [
                ['شباب 18-30', 'CAMPAIGN_PAUSED', ['genders' => [1], 'age_min' => 18, 'age_max' => 30, 'geo_locations' => ['countries' => ['EG']]], ['G07']],
            ]],
        ];

        $id = 9000;
        $daily = $breakdowns = $extras = [];
        foreach ($plan as [$cName, $cStatus, $cBudget, $sets]) {
            $cid = 'demo'.$id++;
            $this->entity($cid, 'campaign', $cName, $cStatus, $today->subDays(40), ['daily_budget' => $cBudget, 'objective' => 'OUTCOME_ENGAGEMENT']);
            foreach ($sets as [$sName, $sStatus, $targeting, $ads]) {
                $sid = 'demo'.$id++;
                $this->entity($sid, 'adset', $sName, $sStatus, $today->subDays(38), ['campaign_id' => $cid, 'daily_budget' => $cBudget ? null : 180, 'targeting' => $targeting]);
                foreach ($ads as $i => $aName) {
                    $aid = 'demo'.$id++;
                    $video = ! str_contains($aName, 'صورة');
                    $status = $aName === 'TA03' ? 'DISAPPROVED' : ($sStatus === 'ACTIVE' ? 'ACTIVE' : $sStatus);
                    $this->entity($aid, 'ad', $aName, $status, $today->subDays(30 - $i * 6), [
                        'campaign_id' => $cid, 'adset_id' => $sid,
                        'creative' => ['id' => "c$aid"] + ($video ? ['video_id' => "v$aid"] : []),
                        'issues' => $status === 'DISAPPROVED' ? ['سبب الرفض من Meta بيظهر هنا'] : [],
                    ]);
                    $q = mt_rand(60, 140) / 100;
                    for ($d = 29 - $i * 6; $d >= 0; $d--) {
                        if (($cStatus === 'PAUSED' && $d < 9) || ($status === 'DISAPPROVED' && $d < 4)) {
                            continue;
                        }
                        $date = $today->subDays($d)->toDateString();
                        $spend = round(mt_rand(70, 190) * ($d === 0 ? .4 : 1), 2);
                        $imp = (int) ($spend / mt_rand(38, 62) * 1000);
                        $clicks = (int) ($imp * mt_rand(8, 24) / 1000 * $q);
                        $conv = (int) ($clicks * mt_rand(18, 42) / 100);
                        $v3 = $video ? (int) ($imp * mt_rand(20, 38) / 100 * $q) : null;
                        $tp = $video ? (int) ($v3 * mt_rand(18, 34) / 100) : null;
                        $row = [
                            'spend' => $spend, 'impressions' => $imp, 'link_clicks' => $clicks, 'conversations' => $conv,
                            'purchases' => mt_rand(0, 5) === 0 ? 1 : 0, 'video_3s' => $v3, 'thruplays' => $tp,
                        ];
                        foreach ([[$cid, 'campaign'], [$sid, 'adset'], [$aid, 'ad']] as [$eid, $level]) {
                            $key = "$eid|$date";
                            $daily[$key] ??= ['account_id' => self::ACCOUNT, 'level' => $level, 'entity_id' => $eid, 'date' => $date, 'avg_watch' => $video ? mt_rand(30, 80) / 10 : null];
                            $extra = ['reach' => (int) ($imp / 1.18)] + ($video ? ['video_p25' => (int) ($v3 * .62), 'video_p50' => (int) ($v3 * .38), 'video_p75' => (int) ($v3 * .24), 'video_p100' => (int) ($v3 * .15)] : ['video_p25' => null, 'video_p50' => null, 'video_p75' => null, 'video_p100' => null]);
                            foreach ($row + $extra as $k => $v) {
                                $daily[$key][$k] = $v === null ? ($daily[$key][$k] ?? null) : ($daily[$key][$k] ?? 0) + $v;
                            }
                        }
                        $this->split($breakdowns, $aid, $date, $row);
                        $extras[] = ['account_id' => self::ACCOUNT, 'ad_id' => $aid, 'date' => $date] + $this->extras($row);
                    }
                }
            }
        }
        foreach (array_chunk(array_values($daily), 200) as $c) {
            DB::table('insights_daily')->insert($c);
        }
        foreach (array_chunk($extras, 200) as $c) {
            DB::table('ad_extras_daily')->insert($c);
        }
        foreach (array_chunk($breakdowns, 300) as $c) {
            DB::table('insight_breakdowns')->insert($c);
        }
        $this->periods($today);
        $this->sales($today);
        SyncRun::create(['account_id' => self::ACCOUNT, 'kind' => 'backfill', 'status' => 'done', 'steps' => [], 'finished_at' => now()]);
        $this->info('تم. الأرقام دي وهمية. للمسح: php artisan demo:seed --clear');

        return self::SUCCESS;
    }

    /** وصول تقريبي لفترتي 7 و30 يوم، بدل اللي Meta بترجعه في الحقيقي. */
    private function periods(CarbonImmutable $today): void
    {
        foreach ([6, 29] as $back) {
            $since = $today->subDays($back)->toDateString();
            foreach (['account', 'campaign', 'adset', 'ad'] as $level) {
                $id = DB::table('insight_periods')->insertGetId(['account_id' => self::ACCOUNT, 'level' => $level, 'since' => $since, 'until' => $today->toDateString(), 'status' => 'ready', 'fetched_at' => now()]);
                $sums = DB::table('insights_daily')->where('account_id', self::ACCOUNT)->where('level', $level === 'account' ? 'campaign' : $level)->where('date', '>=', $since)
                    ->groupBy('entity_id')->selectRaw('entity_id, SUM(impressions) as i, AVG(avg_watch) as w')->get();
                if ($level === 'account') {
                    $sums = collect([(object) ['entity_id' => self::ACCOUNT, 'i' => $sums->sum('i'), 'w' => null]]);
                }
                DB::table('insight_period_rows')->insert($sums->map(fn ($r) => [
                    'insight_period_id' => $id, 'entity_id' => $r->entity_id, 'reach' => (int) ($r->i / 1.7), 'frequency' => 1.7, 'avg_watch' => $r->w,
                    'quality_ranking' => $level === 'ad' ? ['ABOVE_AVERAGE', 'AVERAGE', 'BELOW_AVERAGE_35'][crc32($r->entity_id) % 3] : null,
                ])->all());
            }
        }
    }

    private function sales(CarbonImmutable $today): void
    {
        $sources = ['15M', 'M15', '1ST', 'ST1', '03TA', 'M16', 'ST2', 'A01', 'A1', '', 'صفحة', 'Z99'];
        $rows = [];
        for ($i = 0; $i < 70; $i++) {
            $payment = ['كامل', 'كامل', 'كامل', 'تقسيط', 'طيسقت', 'تكملة قسط'][mt_rand(0, 5)];
            $source = $sources[mt_rand(0, count($sources) - 1)];
            $phone = '2010000000'.str_pad((string) ($i % 64), 2, '0', STR_PAD_LEFT);
            $missing = $i % 23 === 5;
            $rows[] = [
                'tab' => 'demo', 'row_number' => $i + 2, 'date' => $today->subDays(mt_rand(0, 25))->toDateString(),
                'name' => Crypt::encryptString("عميل تجريبي $i"), 'phone' => Crypt::encryptString($phone), 'phone_key' => hash('sha256', $phone),
                'course' => 'كورس تجريبي', 'price' => $missing ? null : [900, 1200, 500][mt_rand(0, 2)], 'payment' => $payment, 'payment_type' => Normalizer::payment($payment),
                'source' => $source ?: null, 'code_key' => Normalizer::sourceKey($source), 'moderator' => ['منى', 'سارة'][mt_rand(0, 1)],
                'issues' => $missing ? json_encode(['السعر ناقص'], JSON_UNESCAPED_UNICODE) : null, 'duplicate_of' => null,
            ];
        }
        DB::table('sales')->insert(SheetSync::markDuplicates($rows));
        DB::table('sheet_syncs')->insert(['ok' => true, 'rows' => count($rows), 'finished_at' => now()]);
    }

    private function extras(array $r): array
    {
        $of = fn ($k, $share) => $r[$k] === null ? null : (int) ($r[$k] * $share);

        return array_replace(array_fill_keys(ExtrasParser::COLUMNS, 0), [
            'clicks' => $of('link_clicks', 1.9), 'outbound_clicks' => $of('link_clicks', .7), 'post_engagement' => $of('link_clicks', 3), 'purchase_value' => $r['purchases'] * 900,
            'video_plays' => $of('video_3s', 2.4), 'video_2s' => $of('video_3s', 1.2), 'video_30s' => $of('thruplays', .5), 'video_p95' => $of('thruplays', .4),
            'reactions' => $of('link_clicks', .5), 'comments' => $of('link_clicks', .1), 'shares' => $of('link_clicks', .05), 'saves' => $of('link_clicks', .08), 'new_contacts' => $of('conversations', .8),
        ]);
    }

    private function split(array &$out, string $ad, string $date, array $row): void
    {
        $kinds = [
            'age_gender' => [['18-24', 'female', .16], ['25-34', 'female', .3], ['35-44', 'female', .14], ['18-24', 'male', .12], ['25-34', 'male', .2], ['35-44', 'male', .08]],
            'placement' => [['facebook', 'feed', .38], ['instagram', 'instagram_stories', .22], ['instagram', 'instagram_reels', .24], ['facebook', 'facebook_reels', .16]],
            'region' => [['Cairo Governorate', '', .44], ['Giza Governorate', '', .26], ['Alexandria Governorate', '', .18], ['Dakahlia Governorate', '', .12]],
        ];
        foreach ($kinds as $kind => $parts) {
            foreach ($parts as [$k1, $k2, $share]) {
                $out[] = ['account_id' => self::ACCOUNT, 'ad_id' => $ad, 'date' => $date, 'kind' => $kind, 'key1' => $k1, 'key2' => $k2]
                    + array_map(fn ($v) => $v === null ? null : round($v * $share, is_float($v) ? 2 : 0), $row);
            }
        }
    }

    private function entity(string $id, string $level, string $name, string $status, CarbonImmutable $start, array $extra): void
    {
        MetaEntity::create(['id' => $id, 'account_id' => self::ACCOUNT, 'level' => $level, 'name' => $name, 'effective_status' => $status, 'start_time' => $start->utc(), 'synced_at' => now()] + $extra);
        $budget = $extra['daily_budget'] ?? null;
        foreach ([10 => $budget ? $budget * .8 : null, 3 => $budget, 0 => $budget] as $ago => $b) {
            DB::table('entity_snapshots')->insert(['entity_id' => $id, 'date' => CarbonImmutable::now('Africa/Cairo')->subDays($ago)->toDateString(), 'effective_status' => $status, 'daily_budget' => $b]);
        }
    }

    private function clear(): void
    {
        DB::table('sales')->where('tab', 'demo')->delete();
        DB::table('ad_tags')->where('ad_id', 'like', 'demo%')->delete();
        DB::table('ad_notes')->where('entity_id', 'like', 'demo%')->delete();
        DB::table('entity_snapshots')->where('entity_id', 'like', 'demo%')->delete();
        foreach (['meta_entities', 'insights_daily', 'ad_extras_daily', 'insight_breakdowns', 'insight_periods', 'sync_runs'] as $t) {
            DB::table($t)->where('account_id', self::ACCOUNT)->delete();
        }
    }
}
