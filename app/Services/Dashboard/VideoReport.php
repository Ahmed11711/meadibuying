<?php

namespace App\Services\Dashboard;

use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use App\Services\Meta\ExtrasParser;
use App\Services\Sales\CodeMatcher;
use App\Services\Sales\SalesReport;
use App\Support\Prefs;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** أداء كل فيديو. الفيديو المستخدم في أكتر من إعلان بيظهر مرة واحدة بمجموع أرقامه. */
class VideoReport
{
    private const SUMS = ['spend', 'impressions', 'link_clicks', 'conversations', 'purchases', 'orders', 'installments', 'collected'];

    /** null = مفيش فيديو في الإعلان، فمجموع كله null بيفضل null. */
    private const VIDEO_SUMS = ['video_3s', 'thruplays', 'video_p25', 'video_p50', 'video_p75', 'video_p100'];

    private readonly string $account;

    public function __construct(private readonly IntegrationSetting $settings)
    {
        $this->account = (string) $settings->meta_account_id;
    }

    /** @param array{campaign?: ?string, adset?: ?string, slice?: ?string} $by */
    public function build(string $since, string $until, array $by = []): array
    {
        $ads = new AdsReport($this->settings);
        $report = $ads->rows('ad', $since, $until, $by['campaign'] ?? null, $by['adset'] ?? null);
        $slice = ($by['slice'] ?? null) ? $this->slice($by['slice'], $since, $until) : null;
        $extras = $slice === null ? $this->extras($since, $until) : [];
        $rules = $ads->hasSales() && $slice === null ? Prefs::rules() : null;
        $matcher = new CodeMatcher($this->account);
        // إعلان عمره ما اتربط بأي أوردر، وفيه أوردرات تايهة: منقدرش نقول إنه خسران.
        $linked = $matcher->totals('ad', '1000-01-01', '9999-12-31');
        $lost = $this->unattributed($matcher, $since, $until);

        $creatives = MetaEntity::where('account_id', $this->account)->where('level', 'ad')->get(['id', 'creative'])->mapWithKeys(fn ($e) => [$e->id => $e->creative]);
        $objectives = MetaEntity::where('account_id', $this->account)->where('level', 'campaign')->pluck('objective', 'id');
        $empty = array_fill_keys(ExtrasParser::COLUMNS, null);

        $rows = collect($report['rows'])
            ->filter(fn ($r) => $r['is_video'] || $r['video_3s'] !== null)
            ->filter(fn ($r) => $slice === null || isset($slice[$r['id']]))
            ->map(fn ($r) => ($slice[$r['id']] ?? []) + $r + ($extras[$r['id']] ?? $empty) + [
                'objective' => $objectives[$r['campaign']['id'] ?? ''] ?? null, 'cta' => $creatives[$r['id']]['call_to_action_type'] ?? null,
            ])
            ->groupBy(fn ($r) => isset($creatives[$r['id']]['video_id']) ? "v{$creatives[$r['id']]['video_id']}" : "a{$r['id']}")
            ->map(function ($group) use ($rules, $linked, $lost, $slice) {
                $row = $this->merge($group->sortByDesc('spend')->values()->all(), $rules);
                $known = $rules && ($lost === 0 || $group->contains(fn ($r) => isset($linked[$r['id']])));

                return $row + self::rates($row) + ($slice === null ? self::result($row, $known) : ['result' => 'slice', 'profit' => null]);
            })->values()->all();

        return ['rows' => self::segment($rows), 'period' => $report['period'], 'unattributed' => $lost,
            // المؤشرات الجديدة بتظهر لما تتجاب لكل أيام الفترة.
            'extras_pending' => $slice === null && collect($rows)->contains(fn ($r) => $r['impressions'] > 0 && $r['clicks'] === null)];
    }

    /** @param list<array> $ads مترتبين بالصرف، والأول هو اللي بيتعرض. */
    private function merge(array $ads, ?array $rules): array
    {
        $row = $ads[0];
        $row['ads'] = array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['name'], 'status' => $r['status'], 'spend' => $r['spend'], 'orders' => $r['orders'], 'objective' => $r['objective'], 'cta' => $r['cta'],
            'campaign' => $r['campaign']['name'] ?? null, 'adset' => $r['adset']['name'] ?? null], $ads);
        if (count($ads) === 1) {
            return $row;
        }
        foreach (self::SUMS as $k) {
            $row[$k] = $row[$k] === null ? null : array_sum(array_column($ads, $k)); // null = شريحة من غير مبيعات
        }
        foreach (self::VIDEO_SUMS as $k) {
            $v = array_filter(array_column($ads, $k), fn ($x) => $x !== null);
            $row[$k] = $v ? array_sum($v) : null;
        }
        // إعلان ظهر وأرقامه الإضافية ناقصة: المجموع هيبقى أقل من الحقيقة، فمنعرضوش.
        $shown = array_filter($ads, fn ($r) => $r['impressions'] > 0);
        foreach (ExtrasParser::COLUMNS as $k) {
            $v = array_column($shown, $k);
            $row[$k] = $v && ! in_array(null, $v, true) ? array_sum($v) : null;
        }
        $row['cpm'] = Metrics::div($row['spend'] * 1000, $row['impressions']);
        $row['link_ctr'] = Metrics::div($row['link_clicks'] * 100, $row['impressions']);
        $row = Metrics::derive($row) + $row;
        // دول مينفعش يتجمعوا من كذا إعلان.
        $row['reach'] = $row['frequency'] = $row['avg_watch'] = $row['unique_clicks'] = null;

        $active = array_filter($ads, fn ($r) => $r['status'] === 'ACTIVE');
        $row['status'] = $active ? 'ACTIVE' : $row['status'];
        // القرار بأعلى تكرار فيهم، عشان "زوّد" متطلعش لفيديو الناس زهقت منه.
        $row['decision'] = $rules && $active ? Metrics::decide(['frequency' => max(array_column($ads, 'frequency'))] + $row, $rules) : null;

        return $row;
    }

    /** الربح = المحصل من الشيت − الصرف، من غير أي مصاريف تانية. result: win | loss | even | unknown | idle */
    public static function result(array $r, bool $known): array
    {
        if ($r['spend'] <= 0 && $r['collected'] <= 0) {
            return ['result' => 'idle', 'profit' => null];
        }
        if (! $known) {
            return ['result' => 'unknown', 'profit' => null];
        }
        $profit = round($r['collected'] - $r['spend'], 2);

        return ['result' => $profit > 0 ? 'win' : ($profit < 0 ? 'loss' : 'even'), 'profit' => $profit];
    }

    /** عالي = وصل لمتوسط فيديوهات الفترة أو عدّاه. segment: أول حرف المشاهدة والتاني المبيعات (H/L). */
    public static function segment(array $rows): array
    {
        $views = collect($rows)->where('result', '!=', 'idle')->whereNotNull('video_3s')->avg('video_3s');
        $orders = collect($rows)->whereNotIn('result', ['idle', 'unknown', 'slice'])->avg('orders');

        return array_map(fn ($r) => $r + ['segment' => in_array($r['result'], ['idle', 'unknown', 'slice'], true) || $r['video_3s'] === null ? null
            : ($r['video_3s'] > 0 && $r['video_3s'] >= $views ? 'H' : 'L').($r['orders'] > 0 && $r['orders'] >= $orders ? 'H' : 'L')], $rows);
    }

    private static function rates(array $r): array
    {
        $div = Metrics::div(...);

        return [
            'ctr_all' => $div($r['clicks'], $r['impressions'], 100),
            'unique_ctr' => $div($r['unique_clicks'], $r['reach'], 100),
            'outbound_ctr' => $div($r['outbound_clicks'], $r['impressions'], 100),
            'engagement_rate' => $div($r['post_engagement'], $r['impressions'], 100),
            'complete_rate' => $div($r['video_p100'], $r['video_3s'], 100),
            'cpc_all' => $div($r['spend'], $r['clicks']),
            'cpc_link' => $div($r['spend'], $r['link_clicks']),
            'cpp' => $div($r['spend'], $r['reach'], 1000),
            'cost_per_3s' => $div($r['spend'], $r['video_3s']),
            'cost_per_15s' => $div($r['spend'], $r['thruplays']),
            'cost_per_landing' => $div($r['spend'], $r['landing_views']),
            'cost_per_lead' => $div($r['spend'], $r['leads']),
            'cost_per_contact' => $div($r['spend'], $r['new_contacts']),
            'cost_per_purchase' => $div($r['spend'], $r['purchases']),
            'meta_roas' => $div($r['purchase_value'], $r['spend']),
        ];
    }

    /** مجموع المؤشرات الإضافية لكل إعلان. المؤشر الناقص في أي يوم اتعرض فيه الإعلان بيرجع null. */
    private function extras(string $since, string $until): array
    {
        $q = DB::table('insights_daily as d')->leftJoin('ad_extras_daily as x', fn ($j) => $j->on('x.ad_id', '=', 'd.entity_id')->on('x.date', '=', 'd.date'))
            ->where('d.account_id', $this->account)->where('d.level', 'ad')->whereBetween('d.date', [$since, $until])
            ->groupBy('d.entity_id')->select('d.entity_id');
        foreach (ExtrasParser::COLUMNS as $c) {
            $q->selectRaw("CASE WHEN COUNT(x.$c) = COUNT(*) THEN SUM(x.$c) END as $c");
        }

        return $q->get()->mapWithKeys(fn ($r) => [$r->entity_id => collect($r)->except('entity_id')->map(fn ($v) => $v === null ? null : (float) $v)->all()])->all();
    }

    /** أرقام كل إعلان جوه شريحة واحدة: "kind|key1|key2" و * = الكل. المبيعات من الشيت مش بتتقسم بيها. */
    private function slice(string $slice, string $since, string $until): array
    {
        [$kind, $a, $b] = array_pad(explode('|', $slice, 3), 3, '*');
        $q = $this->breakdowns($since, $until)->where('kind', $kind)
            ->when($a !== '*', fn ($q) => $q->where('key1', $a))->when($b !== '*', fn ($q) => $q->where('key2', $b))
            ->groupBy('ad_id')->select('ad_id');
        $sums = ['spend', 'impressions', 'link_clicks', 'conversations', 'purchases', 'video_3s', 'thruplays'];
        foreach ($sums as $c) {
            $q->selectRaw("SUM($c) as $c");
        }
        // اللي Meta مش بتقسمه عندنا لازم يفضى، عشان ميظهرش رقم الإعلان كله.
        $blank = array_fill_keys(['orders', 'installments', 'collected', 'reach', 'frequency', 'avg_watch', 'unique_clicks', 'video_p25', 'video_p50', 'video_p75', 'video_p100', 'decision', ...ExtrasParser::RANKINGS], null);

        return $q->get()->mapWithKeys(function ($r) use ($blank, $sums) {
            $row = $blank;
            foreach ($sums as $c) {
                $row[$c] = $r->$c === null ? null : (float) $r->$c;
            }
            $row['cpm'] = Metrics::div($row['spend'], $row['impressions'], 1000);
            $row['link_ctr'] = Metrics::div($row['link_clicks'], $row['impressions'], 100);

            return [$r->ad_id => $row + Metrics::derive($row)];
        })->all();
    }

    private function breakdowns(string $since, string $until): Builder
    {
        return DB::table('insight_breakdowns')->where('account_id', $this->account)->whereBetween('date', [$since, $until]);
    }

    /** اختيارات الفلاتر الموجودة فعلاً في الحساب. */
    public function options(string $since, string $until): array
    {
        $names = fn ($level) => MetaEntity::where('account_id', $this->account)->where('level', $level)->orderBy('name')->get(['id', 'name', 'campaign_id'])->toArray();

        return [
            'campaigns' => $names('campaign'), 'adsets' => $names('adset'),
            'slices' => $this->breakdowns($since, $until)->distinct()->orderBy('kind')->orderBy('key1')->orderBy('key2')->get(['kind', 'key1', 'key2'])->groupBy('kind'),
        ];
    }

    /** أوردرات الفترة اللي من غير كود، أو كودها مش مربوط بإعلان. */
    private function unattributed(CodeMatcher $matcher, string $since, string $until): int
    {
        $none = (int) DB::table('sales')->whereBetween('date', [$since, $until])->whereNull('code_key')->selectRaw(SalesReport::SUMS)->value('orders');

        return $none + (int) SalesReport::byCode($since, $until)
            ->filter(fn ($r) => in_array($matcher->match($r->code_key)['status'], ['none', 'ambiguous'], true))->sum('orders');
    }
}
