<?php

namespace App\Services\Dashboard;

/** المؤشرات. null = "—" (قسمة على صفر أو مفيش فيديو). */
class Metrics
{
    public static function div(float|int|null $a, float|int|null $b, float $times = 1): ?float
    {
        return $a === null || ! $b ? null : $a * $times / $b;
    }

    public static function derive(array $r): array
    {
        return [
            'conv_rate_impressions' => self::div($r['conversations'], $r['impressions'], 100),
            'conv_rate_clicks' => self::div($r['conversations'], $r['link_clicks'], 100),
            'close_rate' => self::div($r['orders'], $r['conversations'], 100),
            'hook_rate' => self::div($r['video_3s'], $r['impressions'], 100),
            'hold_rate' => self::div($r['thruplays'], $r['video_3s'], 100),
            'cost_per_conversation' => self::div($r['spend'], $r['conversations']),
            'cost_per_order' => self::div($r['spend'], $r['orders']),
            'roas' => self::div($r['collected'], $r['spend']),
            'not_bought' => $r['conversations'] - $r['orders'],
            'orders_diff' => $r['orders'] - $r['purchases'],
        ];
    }

    /**
     * @return array{action: string, reason: string}|null
     *                                                    action: scale | watch | stop | early
     */
    public static function decide(array $r, array $rules): ?array
    {
        $target = (float) ($rules['target_cpa'] ?? 0);
        if ($target <= 0 || $r['spend'] <= 0) {
            return null;
        }
        $min = $rules['min_spend'] === null ? $target : (float) $rules['min_spend'];
        $n = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
        $out = fn ($action, $reason) => compact('action', 'reason');

        if ($r['spend'] < $min) {
            return $out('early', "صرف {$n($r['spend'])} بس، وأقل صرف للحكم {$n($min)}.");
        }
        $stop = $target * $rules['stop_pct'] / 100;
        if ($r['orders'] <= 0) {
            return $r['spend'] >= $stop
                ? $out('stop', "صرف {$n($r['spend'])} من غير ولا أوردر، والحد {$n($stop)}.")
                : $out('watch', "صرف {$n($r['spend'])} ولسه مفيش أوردر. الإيقاف عند {$n($stop)}.");
        }
        $cpa = $r['spend'] / $r['orders'];
        if ($cpa >= $stop) {
            return $out('stop', "تكلفة البيع {$n($cpa)}، والحد {$n($stop)}.");
        }
        if ($cpa <= $target * $rules['scale_pct'] / 100) {
            if ($r['orders'] < $rules['min_orders']) {
                return $out('watch', "تكلفة البيع {$n($cpa)} كويسة، بس {$r['orders']} أوردر مش كفاية للحكم.");
            }
            if (($r['frequency'] ?? 0) > $rules['max_frequency']) {
                return $out('watch', "تكلفة البيع {$n($cpa)} كويسة، بس التكرار عالي ({$n($r['frequency'])}).");
            }

            return $out('scale', "تكلفة البيع {$n($cpa)}، أقل من المستهدف {$n($target)} بفرق كويس.");
        }

        return $out('watch', $cpa <= $target
            ? "تكلفة البيع {$n($cpa)}، قريبة من المستهدف {$n($target)}."
            : "تكلفة البيع {$n($cpa)}، أعلى من المستهدف {$n($target)} ولسه تحت حد الإيقاف.");
    }

    /**
     * أضعف خطوة = أقل نسبة مقارنة بمتوسط إعلانات الحساب في نفس الفترة.
     * المقارنة بالنسبة المجردة هتختار نفس الخطوة دايماً، لأن المراحل مختلفة بطبيعتها.
     */
    public static function funnel(array $r, array $average): array
    {
        $labels = ['impressions' => 'ظهور', 'video_3s' => 'مشاهدة 3 ثواني', 'thruplays' => 'ThruPlay', 'conversations' => 'محادثة', 'orders' => 'شراء'];
        if ($r['video_3s'] === null) {
            unset($labels['video_3s'], $labels['thruplays']);
        }
        $steps = [];
        $prev = $weakest = null;
        $worst = 1.0;
        foreach ($labels as $key => $label) {
            $rate = $prev ? self::div($r[$key], $r[$prev], 100) : null;
            $avg = $prev ? self::div($average[$key] ?? null, $average[$prev] ?? null, 100) : null;
            if ($rate !== null && $avg && $rate / $avg < $worst) {
                $worst = $rate / $avg;
                $weakest = $key;
            }
            $steps[] = ['key' => $key, 'label' => $label, 'value' => $r[$key], 'rate' => $rate, 'average' => $avg];
            $prev = $key;
        }

        return ['steps' => $steps, 'weakest' => $weakest];
    }
}
