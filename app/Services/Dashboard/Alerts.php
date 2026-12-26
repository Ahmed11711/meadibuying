<?php

namespace App\Services\Dashboard;

use App\Models\IntegrationSetting;
use App\Services\Meta\MetaSync;
use App\Support\Prefs;

/** تنبيهات آخر 7 أيام على مستوى الإعلان. */
class Alerts
{
    public function build(IntegrationSetting $s): array
    {
        $today = MetaSync::today($s);
        $d = fn (int $ago) => $today->subDays($ago)->toDateString();
        $report = new AdsReport($s);
        $now = $report->rows('ad', $d(6), $d(0))['rows'];
        $before = array_column($report->rows('ad', $d(13), $d(7), withPeriod: false)['rows'], null, 'id');

        $out = [];
        foreach ($now as $r) {
            foreach (self::forAd($r, $before[$r['id']] ?? null, Prefs::rules(), $report->hasSales()) as $alert) {
                $out[] = $alert + ['ad' => ['id' => $r['id'], 'name' => $r['name'], 'status' => $r['status'], 'campaign' => $r['campaign']['name'] ?? '']];
            }
        }
        usort($out, fn ($a, $b) => $a['level'] <=> $b['level'] ?: $b['spend'] <=> $a['spend']);

        return $out;
    }

    /** level: 1 مهم، 2 راجعه */
    public static function forAd(array $r, ?array $before, array $rules, bool $hasSales): array
    {
        $n = fn ($v) => number_format((float) $v, 2);
        $out = [];
        $add = function (string $type, int $level, string $text) use (&$out, $r) {
            $out[] = ['type' => $type, 'level' => $level, 'text' => $text, 'spend' => $r['spend']];
        };

        if (in_array($r['status'], ['DISAPPROVED', 'WITH_ISSUES'], true)) {
            $add('rejected', 1, ($r['status'] === 'DISAPPROVED' ? 'الإعلان مرفوض.' : 'الإعلان فيه مشكلة.').($r['issues'] ? ' '.$r['issues'][0] : ''));
        }
        if ($r['status'] !== 'ACTIVE') {
            return $out;
        }
        $min = $rules['min_spend'] ?? $rules['target_cpa'];
        if ($hasSales && $min && $r['spend'] >= $min && $r['orders'] === 0) {
            $add('no_sales', 1, "صرف {$n($r['spend'])} في آخر 7 أيام من غير ولا أوردر.");
        }
        if ($hasSales && $before && $r['orders'] && $before['orders'] && (! $min || $r['spend'] >= $min)) {
            [$cpa, $old] = [$r['cost_per_order'], $before['cost_per_order']];
            if ($old > 0 && ($rise = ($cpa / $old - 1) * 100) >= $rules['cpa_rise_pct']) {
                $add('cpa_up', 2, "تكلفة البيع زادت {$n($rise)}%: من {$n($old)} لـ {$n($cpa)} عن الأسبوع اللي قبله.");
            }
        }
        if (($r['frequency'] ?? 0) > $rules['max_frequency']) {
            $add('frequency', 2, "التكرار {$n($r['frequency'])} في آخر 7 أيام، والحد {$n($rules['max_frequency'])}.");
        }

        return $out;
    }
}
