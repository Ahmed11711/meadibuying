<?php

namespace App\Services\Dashboard;

/**
 * "ليه نجح أو فشل؟" من الأرقام والـ Tags بس. الكود مش بيشوف محتوى الفيديو،
 * فالنتيجة سبب محتمل، ولو البيانات قليلة بيقول كده بدل ما يخمن.
 */
class Explain
{
    /** البسط، المقام، الضارب، أقل مقام للحكم، الأعلى أحسن؟، [لو قوي]، [لو ضعيف، اقتراح] */
    private const FACTORS = [
        'hook_rate' => ['Hook rate (أول 3 ثواني)', 'video_3s', 'impressions', 100, 1000, true,
            'البداية بتوقف الناس', 'ناس أكتر من المعتاد بتعدي الفيديو في أول 3 ثواني', 'جرب بداية مختلفة لنفس الفيديو: جملة أو مشهد أقوى في أول 3 ثواني.'],
        'hold_rate' => ['Hold rate (التكملة)', 'thruplays', 'video_3s', 100, 300, true,
            'اللي بيبدأ الفيديو بيكمله', 'الناس بتبدأ الفيديو ومبتكملوش', 'قصّر الفيديو، أو قرّب الفكرة الأساسية من البداية.'],
        'link_ctr' => ['CTR للرابط', 'link_clicks', 'impressions', 100, 1000, true,
            'الإعلان بيخلي الناس تضغط', 'الناس بتشوف الإعلان ومبتضغطش', 'وضّح العرض، واطلب من الناس تبعت رسالة بشكل مباشر.'],
        'conv_rate_clicks' => ['المحادثات ÷ النقرات', 'conversations', 'link_clicks', 100, 50, true,
            'اللي بيضغط بيبعت رسالة فعلاً', 'ناس بتضغط ومبتبعتش رسالة', 'راجع رسالة الترحيب والرسالة الجاهزة في واتساب.'],
        'close_rate' => ['نسبة الإغلاق', 'orders', 'conversations', 100, 20, true,
            'اللي بيكلمك منه بيشترك أكتر من المعتاد', 'ناس بتكلمك ومبتشتركش', 'راجع المحادثات: ممكن الإعلان بيجيب ناس مش مناسبة، أو السعر مش واضح فيه، أو الرد متأخر.'],
        'cpm' => ['CPM (تكلفة الألف ظهور)', 'spend', 'impressions', 1000, 1000, false,
            'الظهور أرخص من المعتاد', 'الظهور نفسه أغلى من المعتاد', 'جرب جمهور أوسع أو أماكن ظهور أكتر.'],
    ];

    private const MIN_CONVERSATIONS = 20;

    private const TAGS = ['hook' => 'نوع البداية', 'offer' => 'العرض', 'format' => 'الشكل'];

    /**
     * @param  list<array>  $peers  الإعلانات اللي بيتقارن بيها، من غيره هو
     */
    public static function run(array $ad, array $peers, array $rules, bool $hasSales): array
    {
        $peers = array_values(array_filter($peers, fn ($p) => $p['id'] !== $ad['id'] && $p['impressions'] > 0));
        [$num, $label] = $hasSales ? ['orders', 'تكلفة البيع'] : ['conversations', 'تكلفة المحادثة'];

        $strengths = $weaknesses = [];
        $verdict = self::verdict($ad, $peers, $rules, $hasSales);
        foreach (self::FACTORS as $key => $f) {
            if (! $hasSales && $key === 'close_rate') {
                continue;
            }
            [$name, $a, $b, $times, $min, $high, $good, $bad, $tip] = $f;
            [$pa, $pb] = self::pool($peers, $a, $b);
            if ($ad[$a] === null || $ad[$b] < $min || $pb < $min || ! $pa) {
                continue;
            }
            $mine = $ad[$a] / $ad[$b];
            $avg = $pa / $pb;
            $ratio = $high ? $mine / $avg : ($mine > 0 ? $avg / $mine : 1);
            $real = $key === 'cpm' || self::real($ad[$a], $ad[$b], $pa, $pb);
            // إعلان ضعيف ونسبة إغلاقه أقل: ده سبب مهم حتى لو الفرق لسه ممكن يكون صدفة، فبيظهر ومكتوب عليه كده.
            $maybe = ! $real && $key === 'close_rate' && $ratio <= 0.8 && $verdict['verdict'] === 'fail';
            if (($ratio < 1.2 && $ratio > 0.8) || (! $real && ! $maybe)) {
                continue;
            }
            $item = ['key' => $key, 'label' => $name, 'value' => $mine * $times, 'average' => $avg * $times, 'ratio' => $ratio, 'maybe' => $maybe];
            $ratio > 1 ? $strengths[] = $item + ['text' => $good] : $weaknesses[] = $item + ['text' => $bad, 'tip' => $tip];
        }
        usort($strengths, fn ($x, $y) => $y['ratio'] <=> $x['ratio']);
        usort($weaknesses, fn ($x, $y) => $x['ratio'] <=> $y['ratio']);
        if (($ad['frequency'] ?? 0) > $rules['max_frequency']) {
            $weaknesses[] = ['key' => 'frequency', 'label' => 'التكرار', 'value' => $ad['frequency'], 'average' => null, 'ratio' => null, 'maybe' => false,
                'text' => 'نفس الناس شافت الإعلان مرات كتير', 'tip' => 'غيّر الكريتيف أو وسّع الجمهور.'];
        }

        return $verdict + [
            'strengths' => $strengths,
            'weaknesses' => $weaknesses,
            'peers' => count($peers),
            'versus' => self::versus($ad, $peers, $num, $label, $rules),
            'tags' => self::tags($ad, $peers, $num, $label),
        ];
    }

    /** verdict: success | fail | mixed | early */
    private static function verdict(array $ad, array $peers, array $rules, bool $hasSales): array
    {
        $n = self::n(...);
        $out = fn ($verdict, $why, $sure = true) => compact('verdict', 'why', 'sure');
        if ($ad['spend'] <= 0) {
            return $out('early', 'الإعلان مصرفش في الفترة دي.', false);
        }

        if (! $hasSales) {
            $avg = Metrics::div(...self::pool($peers, 'spend', 'conversations'));
            if ($ad['conversations'] < self::MIN_CONVERSATIONS || ! $avg) {
                return $out('early', $avg ? "بدأ {$ad['conversations']} محادثة بس، ومحتاج ".self::MIN_CONVERSATIONS.' على الأقل للحكم.' : 'مفيش إعلانات تانية كفاية للمقارنة.', false);
            }
            $cost = $ad['spend'] / $ad['conversations'];
            $why = "تكلفة المحادثة {$n($cost)}، ومتوسط الإعلانات اللي اتقارن بيها {$n($avg)}. الحكم على المحادثات بس لأن مفيش مبيعات مقروءة من الشيت.";

            return $out($cost <= $avg * 0.8 ? 'success' : ($cost >= $avg * 1.2 ? 'fail' : 'mixed'), $why, false);
        }

        $target = (float) ($rules['target_cpa'] ?? 0);
        $avg = Metrics::div(...self::pool($peers, 'spend', 'orders'));
        $base = $target ?: $avg;
        if (! $base) {
            return $out('early', 'مفيش مبيعات كفاية للمقارنة. حدد تكلفة البيع المستهدفة من الإعدادات عشان الحكم يبقى أدق.', false);
        }
        $ref = $target ? "المستهدف {$n($base)}" : "متوسط الإعلانات اللي اتقارن بيها {$n($base)}";
        $min = $rules['min_spend'] ?? $base;
        $stop = $base * ($target ? $rules['stop_pct'] / 100 : 1.5);
        if ($ad['spend'] < $min) {
            return $out('early', "صرف {$n($ad['spend'])} بس، ومحتاج يصرف {$n($min)} على الأقل للحكم.", false);
        }
        if (! $ad['orders']) {
            return $ad['spend'] >= $stop
                ? $out('fail', "صرف {$n($ad['spend'])} من غير ولا أوردر، و{$ref}.", $ad['spend'] >= $base * 3)
                : $out('early', "صرف {$n($ad['spend'])} ولسه مفيش أوردر. الحكم عند صرف {$n($stop)}.", false);
        }
        $cpa = $ad['spend'] / $ad['orders'];
        $why = "تكلفة البيع {$n($cpa)}، و{$ref}.";
        $verdict = $cpa <= $base * ($target ? 1 : 0.8) ? 'success' : ($cpa >= ($target ? $stop : $base * 1.2) ? 'fail' : 'mixed');
        if ($verdict === 'success' && $ad['orders'] < $rules['min_orders']) {
            return $out('early', "$why بس {$n($ad['orders'])} أوردر مش كفاية للحكم.", false);
        }

        return $out($verdict, $why, $ad['orders'] >= 5);
    }

    /** أحسن إعلان تاني في المقارنة، والأرقام جنب بعض. */
    private static function versus(array $ad, array $peers, string $num, string $label, array $rules): ?array
    {
        $min = $num === 'orders' ? max(1, $rules['min_orders']) : self::MIN_CONVERSATIONS;
        $peers = array_filter($peers, fn ($p) => $p[$num] >= $min && $p['spend'] > 0);
        if (! $peers) {
            return null;
        }
        usort($peers, fn ($a, $b) => $a['spend'] / $a[$num] <=> $b['spend'] / $b[$num]);
        $best = $peers[0];
        $rows = [['label' => $label, 'mine' => Metrics::div($ad['spend'], $ad[$num]), 'theirs' => $best['spend'] / $best[$num], 'pct' => false, 'high' => false]];
        foreach (self::FACTORS as $key => [$name, $a, $b, $times, , $high]) {
            if ($num !== 'orders' && $key === 'close_rate') {
                continue;
            }
            [$mine, $theirs] = [Metrics::div($ad[$a], $ad[$b], $times), Metrics::div($best[$a], $best[$b], $times)];
            if ($mine !== null && $theirs !== null) {
                $rows[] = ['label' => $name, 'mine' => $mine, 'theirs' => $theirs, 'pct' => $key !== 'cpm', 'high' => $high];
            }
        }

        return ['id' => $best['id'], 'name' => $best['name'], 'rows' => $rows];
    }

    /** إعلانات ليها نفس الـ Tag مقابل اللي ليها Tag مختلف من نفس النوع. */
    private static function tags(array $ad, array $peers, string $num, string $label): array
    {
        $out = [];
        foreach (self::TAGS as $kind => $name) {
            if (! $value = $ad['tags'][$kind] ?? null) {
                continue;
            }
            $tagged = array_filter([$ad, ...$peers], fn ($p) => ($p['tags'][$kind] ?? null) && $p['spend'] > 0);
            $same = array_filter($tagged, fn ($p) => $p['tags'][$kind] === $value);
            $other = array_filter($tagged, fn ($p) => $p['tags'][$kind] !== $value);
            [$s1, $n1] = self::pool($same, 'spend', $num);
            [$s2, $n2] = self::pool($other, 'spend', $num);
            $min = $num === 'orders' ? 3 : self::MIN_CONVERSATIONS;
            if (count($same) < 2 || count($other) < 2 || $n1 < $min || $n2 < $min) {
                continue;
            }
            $out[] = ['label' => "$name: $value", 'metric' => $label, 'ads' => count($same), 'cost' => $s1 / $n1, 'others' => count($other), 'others_cost' => $s2 / $n2];
        }

        return $out;
    }

    /** مجموع البسط والمقام للإعلانات اللي عندها القيمتين. */
    private static function pool(array $rows, string $a, string $b): array
    {
        $rows = array_filter($rows, fn ($r) => $r[$a] !== null && $r[$b] !== null);

        return [array_sum(array_column($rows, $a)), array_sum(array_column($rows, $b))];
    }

    /** فرق نسبتين أكبر من الصدفة (two-proportion z-test، ثقة 90%). */
    private static function real(float $a, float $n, float $pa, float $pn): bool
    {
        $p = ($a + $pa) / ($n + $pn);
        $se = sqrt(max(0, $p * (1 - $p)) * (1 / $n + 1 / $pn));

        return $se == 0 || abs($a / $n - $pa / $pn) / $se >= 1.645;
    }

    private static function n(float|int $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    }
}
