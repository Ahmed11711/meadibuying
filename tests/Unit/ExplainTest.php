<?php

namespace Tests\Unit;

use App\Services\Dashboard\Explain;
use App\Services\Dashboard\PeriodReport;
use App\Support\Prefs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExplainTest extends TestCase
{
    private function ad(string $id, array $x = []): array
    {
        return $x + ['id' => $id, 'name' => $id, 'spend' => 1000.0, 'impressions' => 20000, 'link_clicks' => 400, 'conversations' => 100, 'orders' => 5, 'video_3s' => 5000, 'thruplays' => 1000, 'frequency' => 1.5, 'tags' => []];
    }

    private function run2(array $ad, ?array $peers = null, array $rules = [], bool $sales = true): array
    {
        return Explain::run($this->ad('me', $ad), $peers ?? [$this->ad('a'), $this->ad('b')], $rules + ['target_cpa' => 200] + Prefs::RULES, $sales);
    }

    public function test_weak_start_is_named_as_the_reason(): void
    {
        $r = $this->run2(['video_3s' => 2000, 'thruplays' => 400, 'spend' => 2000.0]);
        $this->assertSame('fail', $r['verdict']); // 400 والحد 300
        $this->assertSame(['cpm', 'hook_rate'], collect($r['weaknesses'])->pluck('key')->sort()->values()->all());
        $this->assertEqualsWithDelta(10.0, collect($r['weaknesses'])->firstWhere('key', 'hook_rate')['value'], 0.001);
        $this->assertSame([], $r['strengths']);
    }

    public function test_same_numbers_give_no_reason_and_small_samples_are_ignored(): void
    {
        $r = $this->run2([]);
        $this->assertSame([[], []], [$r['strengths'], $r['weaknesses']]);
        // إغلاق 8% مقابل 5% على 100 محادثة: ممكن يكون صدفة
        $this->assertSame([], $this->run2(['orders' => 8])['strengths']);
        $this->assertSame(['close_rate'], array_column($this->run2(['orders' => 20])['strengths'], 'key'));
        // مشاهدات قليلة جداً
        $this->assertNotContains('hook_rate', array_column($this->run2(['impressions' => 500, 'video_3s' => 0])['weaknesses'], 'key'));
    }

    public function test_failing_ad_shows_low_close_rate_marked_as_uncertain(): void
    {
        $r = $this->run2(['orders' => 3]); // 333 والحد 300، والإغلاق 3% مقابل 5%
        $this->assertSame(['fail', 'close_rate', true], [$r['verdict'], $r['weaknesses'][0]['key'], $r['weaknesses'][0]['maybe']]);
        $this->assertSame([], $this->run2(['orders' => 3], rules: ['stop_pct' => 200])['weaknesses']);
    }

    #[DataProvider('verdicts')]
    public function test_verdicts(array $ad, array $rules, string $expected, bool $sure): void
    {
        $r = $this->run2($ad, rules: $rules);
        $this->assertSame([$expected, $sure], [$r['verdict'], $r['sure']]);
    }

    public static function verdicts(): array
    {
        return [
            'on target' => [[], [], 'success', true],
            'few orders' => [['orders' => 1, 'spend' => 200.0], [], 'early', false],
            'above target' => [['spend' => 1200.0], [], 'mixed', true],
            'no spend' => [['spend' => 0.0], [], 'early', false],
            'below min spend' => [['spend' => 100.0, 'orders' => 0], [], 'early', false],
            'no orders at limit' => [['spend' => 300.0, 'orders' => 0], [], 'fail', false],
            'no orders, triple' => [['spend' => 600.0, 'orders' => 0], [], 'fail', true],
            'no target: vs average' => [['orders' => 10], ['target_cpa' => null], 'success', true],
            'no target: near average' => [[], ['target_cpa' => null], 'mixed', true],
        ];
    }

    public function test_without_sales_it_judges_conversations(): void
    {
        $r = $this->run2(['conversations' => 200, 'orders' => 0], sales: false);
        $this->assertSame(['success', false], [$r['verdict'], $r['sure']]);
        $this->assertNotContains('close_rate', array_column($r['weaknesses'], 'key'));
        $this->assertSame('early', $this->run2(['conversations' => 5], sales: false)['verdict']);
        $this->assertSame('early', $this->run2([], [], sales: false)['verdict']);
    }

    public function test_images_have_no_video_reasons_and_alone_ad_has_no_comparison(): void
    {
        $r = $this->run2(['video_3s' => null, 'thruplays' => null], [$this->ad('a', ['video_3s' => null, 'thruplays' => null])]);
        $this->assertNotContains('Hook rate (أول 3 ثواني)', array_column($r['versus']['rows'], 'label'));
        $r = $this->run2([], []);
        $this->assertSame([0, null, []], [$r['peers'], $r['versus'], $r['strengths']]);
    }

    public function test_best_other_ad_and_tag_pattern(): void
    {
        $tag = fn ($v) => ['tags' => ['hook' => $v]];
        $peers = [$this->ad('me'), $this->ad('a', $tag('سؤال')), $this->ad('b', ['orders' => 10] + $tag('قصة')), $this->ad('c', ['orders' => 10] + $tag('قصة'))];
        $r = $this->run2($tag('سؤال'), $peers);
        $this->assertSame([3, 'b'], [$r['peers'], $r['versus']['id']]);
        $this->assertSame([200.0, 100.0], [$r['tags'][0]['cost'], $r['tags'][0]['others_cost']]);
        $this->assertSame([], $this->run2($tag('سؤال'), [$this->ad('b', $tag('قصة'))])['tags']);
    }

    public function test_report_compares_with_the_matching_period(): void
    {
        $p = PeriodReport::previous(...);
        $this->assertSame(['2026-12-12', '2026-12-18'], $p('2026-12-19', '2026-12-25')); // أسبوع
        $this->assertSame(['2026-12-19', '2026-12-20'], $p('2026-12-26', '2026-12-27')); // أول الأسبوع: نفس الأيام
        $this->assertSame(['2026-11-01', '2026-11-26'], $p('2026-12-01', '2026-12-26'));
        $this->assertSame(['2026-01-01', '2026-01-31'], $p('2026-02-01', '2026-02-28'));
        $this->assertSame(['2026-12-01', '2026-12-10'], $p('2026-12-11', '2026-12-20'));
    }
}
