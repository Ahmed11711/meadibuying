<?php

namespace Tests\Unit;

use App\Services\Dashboard\Alerts;
use App\Services\Dashboard\Metrics;
use App\Support\Prefs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MetricsTest extends TestCase
{
    private function row(array $x = []): array
    {
        return $x + ['status' => 'ACTIVE', 'issues' => [], 'spend' => 1000.0, 'impressions' => 20000, 'link_clicks' => 400, 'conversations' => 100, 'orders' => 5, 'collected' => 4000.0, 'purchases' => 7, 'video_3s' => 5000, 'thruplays' => 1000, 'frequency' => 1.5];
    }

    public function test_every_indicator(): void
    {
        $m = Metrics::derive($this->row());
        $this->assertSame([
            'conv_rate_impressions' => 0.5, 'conv_rate_clicks' => 25.0, 'close_rate' => 5.0, 'hook_rate' => 25.0, 'hold_rate' => 20.0,
            'cost_per_conversation' => 10.0, 'cost_per_order' => 200.0, 'roas' => 4.0, 'not_bought' => 95, 'orders_diff' => -2,
        ], $m);
    }

    public function test_zero_and_missing_video_are_null(): void
    {
        $m = Metrics::derive($this->row(['spend' => 0.0, 'impressions' => 0, 'link_clicks' => 0, 'conversations' => 0, 'orders' => 0, 'video_3s' => null, 'thruplays' => null]));
        foreach (['conv_rate_impressions', 'conv_rate_clicks', 'close_rate', 'hook_rate', 'hold_rate', 'cost_per_conversation', 'cost_per_order', 'roas'] as $k) {
            $this->assertNull($m[$k], $k);
        }
    }

    #[DataProvider('decisions')]
    public function test_decisions(array $row, array $rules, ?string $expected): void
    {
        $this->assertSame($expected, Metrics::decide($this->row($row), $rules + ['target_cpa' => 200] + Prefs::RULES)['action'] ?? null);
    }

    public static function decisions(): array
    {
        return [
            'no target' => [[], ['target_cpa' => null], null],
            'no spend' => [['spend' => 0.0], [], null],
            'too early' => [['spend' => 199.0, 'orders' => 0], [], 'early'],
            'custom min' => [['spend' => 450.0, 'orders' => 3], ['min_spend' => 500], 'early'],
            'zero orders below stop' => [['spend' => 299.0, 'orders' => 0], [], 'watch'],
            'zero orders at stop' => [['spend' => 300.0, 'orders' => 0], [], 'stop'],
            'scale at 80%' => [['spend' => 800.0, 'orders' => 5], [], 'scale'],
            'just over 80%' => [['spend' => 805.0, 'orders' => 5], [], 'watch'],
            'cheap but one order' => [['spend' => 200.0, 'orders' => 1], ['target_cpa' => 250, 'min_spend' => 100], 'watch'],
            'cheap but tired' => [['spend' => 500.0, 'frequency' => 3.5], [], 'watch'],
            'above target' => [['spend' => 1200.0], [], 'watch'],
            'at 150%' => [['spend' => 1500.0], [], 'stop'],
        ];
    }

    public function test_funnel_weakest_is_relative_to_account_average(): void
    {
        $avg = ['impressions' => 100000, 'video_3s' => 25000, 'thruplays' => 10000, 'conversations' => 1000, 'orders' => 50];
        $f = Metrics::funnel($this->row(), $avg);
        $this->assertSame('thruplays', $f['weakest']); // 20% مقابل متوسط 40%
        $this->assertCount(5, $f['steps']);

        $img = Metrics::funnel($this->row(['video_3s' => null, 'thruplays' => null]), $avg);
        $this->assertSame(['impressions', 'conversations', 'orders'], array_column($img['steps'], 'key'));
        $this->assertSame('conversations', $img['weakest']);

        $this->assertNull(Metrics::funnel($this->row(), $this->row())['weakest']); // هو نفسه المتوسط
    }

    public function test_alerts(): void
    {
        $rules = ['target_cpa' => 200] + Prefs::RULES;
        $r = fn ($x) => ($x = $this->row($x)) + Metrics::derive($x);
        $types = fn ($now, $before = null, $ru = null, $sales = true) => array_column(Alerts::forAd($r($now), $before ? $r($before) : null, $ru ?? $rules, $sales), 'type');

        $this->assertSame([], $types([]));
        $this->assertSame(['no_sales'], $types(['orders' => 0]));
        $this->assertSame([], $types(['orders' => 0], sales: false));
        $this->assertSame([], $types(['orders' => 0], ru: Prefs::RULES)); // مفيش حد صرف محدد
        $this->assertSame(['cpa_up'], $types([], ['spend' => 700.0]));
        $this->assertSame([], $types([], ['spend' => 900.0]));
        $this->assertSame(['frequency'], $types(['frequency' => 3.1]));
        $this->assertSame(['rejected'], $types(['status' => 'DISAPPROVED', 'orders' => 0]));
        $this->assertSame([], $types(['status' => 'PAUSED', 'orders' => 0, 'frequency' => 9]));
    }
}
