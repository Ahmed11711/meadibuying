<?php

namespace App\Services\Dashboard;

use App\Models\IntegrationSetting;
use App\Services\Sales\SalesReport;
use App\Services\Sales\TeamReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** تقرير فترة كامل: النتائج، المقارنة بالفترة اللي قبلها، وكل إعلان جاب كام رسالة وكام اشتراك. */
class PeriodReport
{
    public function build(IntegrationSetting $s, string $since, string $until): array
    {
        $ads = new AdsReport($s);
        $has = $ads->hasSales();
        $r = $ads->rows('ad', $since, $until);
        $rows = self::active($r['rows']);
        usort($rows, fn ($a, $b) => [$b['orders'], $b['collected'], $b['spend']] <=> [$a['orders'], $a['collected'], $a['spend']]);

        [$from, $to] = self::previous($since, $until);
        // لو الفترة اللي قبلها مش متسجلة كلها، المقارنة هتبقى مضللة.
        $first = DB::table('insights_daily')->where('account_id', $s->meta_account_id)->min('date');
        $known = $first && substr($first, 0, 10) <= $from;
        $sheet = fn ($a, $b) => array_map(floatval(...), (array) DB::table('sales')->whereBetween('date', [$a, $b])->selectRaw(SalesReport::SUMS)->first());
        $team = new TeamReport;

        return [
            'has_sales' => $has,
            'totals' => self::totals($rows),
            'previous' => ['since' => $from, 'until' => $to, 'totals' => $known ? self::totals(self::active($ads->rows('ad', $from, $to, withPeriod: false)['rows'])) : null],
            'sheet' => $sheet($since, $until),
            'ads' => $rows,
            'campaigns' => $this->campaigns($rows),
            'highlights' => self::highlights($rows, $has),
            'daily' => $this->daily((string) $s->meta_account_id, $since, $until),
            'moderators' => $team->group('moderator', $since, $until),
            'courses' => $team->group('course', $since, $until),
            'period' => $r['period'],
        ];
    }

    /**
     * شهر كامل أو من أول الشهر: بيتقارن بالشهر اللي قبله. أقل من أسبوع: نفس الأيام من الأسبوع اللي قبله.
     * غير كده: نفس عدد الأيام اللي قبل الفترة على طول.
     */
    public static function previous(string $since, string $until): array
    {
        [$a, $b] = [CarbonImmutable::parse($since), CarbonImmutable::parse($until)];
        $days = (int) $a->diffInDays($b) + 1;
        if ($a->day === 1 && $a->isSameMonth($b) && ($days >= 7)) {
            $to = $b->isLastOfMonth() ? $a->subDay() : $b->subMonthNoOverflow();

            return [$a->subMonthNoOverflow()->toDateString(), $to->toDateString()];
        }
        $shift = max(7, $days);

        return [$a->subDays($shift)->toDateString(), $b->subDays($shift)->toDateString()];
    }

    private static function active(array $rows): array
    {
        return array_values(array_filter($rows, fn ($r) => $r['spend'] > 0 || $r['conversations'] || $r['orders'] || $r['collected'] > 0));
    }

    private static function totals(array $rows): array
    {
        $t = [];
        foreach (['spend', 'impressions', 'link_clicks', 'conversations', 'orders', 'installments', 'collected', 'purchases'] as $k) {
            $t[$k] = array_sum(array_column($rows, $k));
        }

        return $t + array_diff_key(Metrics::derive($t + ['video_3s' => null, 'thruplays' => null]), ['hook_rate' => 0, 'hold_rate' => 0]);
    }

    private function campaigns(array $rows): array
    {
        return collect($rows)->groupBy(fn ($r) => $r['campaign']['id'] ?? '')
            ->map(fn ($g) => ['id' => $g[0]['campaign']['id'] ?? null, 'name' => $g[0]['campaign']['name'] ?? '—'] + self::totals($g->all()))
            ->sortByDesc('spend')->values()->all();
    }

    private static function highlights(array $rows, bool $has): array
    {
        if (! $has) {
            return ['best' => null, 'most' => null, 'waste' => null];
        }
        $pick = fn ($r) => $r ? array_intersect_key($r, array_flip(['id', 'name', 'spend', 'orders', 'conversations', 'cost_per_order', 'collected'])) : null;
        $ads = collect($rows);

        return [
            // أوردر واحد ممكن يكون صدفة
            'best' => $pick($ads->filter(fn ($r) => $r['orders'] >= 2 && $r['spend'] > 0)->sortBy('cost_per_order')->first()),
            'most' => $pick($ads->where('conversations', '>', 0)->sortByDesc('conversations')->first()),
            'waste' => $pick($ads->filter(fn ($r) => ! $r['orders'] && $r['spend'] > 0)->sortByDesc('spend')->first()),
        ];
    }

    private function daily(string $account, string $since, string $until): array
    {
        $meta = DB::table('insights_daily')->where('account_id', $account)->where('level', 'ad')->whereBetween('date', [$since, $until])
            ->groupBy('date')->selectRaw('date, SUM(spend) as spend, SUM(conversations) as conversations')->get()->keyBy(fn ($r) => substr($r->date, 0, 10));
        $sales = DB::table('sales')->whereBetween('date', [$since, $until])->groupBy('date')->selectRaw('date, '.SalesReport::SUMS)->get()->keyBy(fn ($r) => substr($r->date, 0, 10));
        $out = [];
        for ($d = CarbonImmutable::parse($since); ($k = $d->toDateString()) <= $until && count($out) < 400; $d = $d->addDay()) {
            $out[] = ['date' => $k, 'spend' => (float) ($meta[$k]->spend ?? 0), 'conversations' => (int) ($meta[$k]->conversations ?? 0), 'orders' => (int) ($sales[$k]->orders ?? 0), 'collected' => (float) ($sales[$k]->collected ?? 0)];
        }

        return $out;
    }
}
