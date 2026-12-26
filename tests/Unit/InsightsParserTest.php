<?php

namespace Tests\Unit;

use App\Services\Dashboard\AdsReport;
use App\Services\Dashboard\Targeting;
use App\Services\Google\SheetsClient;
use App\Services\Meta\InsightsParser;
use App\Support\SecretScrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InsightsParserTest extends TestCase
{
    #[DataProvider('purchases')]
    public function test_purchases_take_first_available_without_summing(array $actions, ?float $expected): void
    {
        $this->assertSame($expected, InsightsParser::purchases($actions));
    }

    public static function purchases(): array
    {
        $a = fn ($t, $v) => ['action_type' => $t, 'value' => $v];

        return [
            'all three' => [[$a('onsite_conversion.purchase', '3'), $a('purchase', '4'), $a('omni_purchase', '5')], 5.0],
            'no omni' => [[$a('onsite_conversion.purchase', '3'), $a('purchase', '4')], 4.0],
            'onsite only' => [[$a('onsite_conversion.purchase', '3')], 3.0],
            'explicit zero wins' => [[$a('omni_purchase', '0'), $a('purchase', '4')], 0.0],
            'none' => [[$a('link_click', '9')], null],
        ];
    }

    public function test_daily_row_is_mapped(): void
    {
        $r = InsightsParser::daily([
            'spend' => '120.55', 'impressions' => '1000', 'reach' => '800', 'inline_link_clicks' => '30',
            'actions' => [
                ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '7'],
                ['action_type' => 'onsite_conversion.messaging_first_reply', 'value' => '99'],
                ['action_type' => 'video_view', 'value' => '400'],
            ],
            'video_thruplay_watched_actions' => [['action_type' => 'video_view', 'value' => '90']],
            'video_p25_watched_actions' => [['action_type' => 'video_view', 'value' => '200']],
            'video_avg_time_watched_actions' => [['action_type' => 'video_view', 'value' => '6']],
        ]);

        $this->assertSame([120.55, 1000, 30, 7, 0, 400, 90], [$r['spend'], $r['impressions'], $r['link_clicks'], $r['conversations'], $r['purchases'], $r['video_3s'], $r['thruplays']]);
        $this->assertSame([800, 200, null, 6.0], [$r['reach'], $r['video_p25'], $r['video_p100'], $r['avg_watch']]);
    }

    public function test_image_ad_has_null_video_not_zero(): void
    {
        $r = InsightsParser::daily(['spend' => '1', 'impressions' => '10']);
        $this->assertNull($r['video_3s']);
        $this->assertNull($r['thruplays']);
        $this->assertSame(0, $r['conversations']);
    }

    public function test_division_by_zero_is_null(): void
    {
        $this->assertNull(AdsReport::div(5, 0));
        $this->assertNull(AdsReport::div(null, 5));
        $this->assertSame(2.5, AdsReport::div(5, 2));
    }

    public function test_targeting_summary(): void
    {
        $s = Targeting::summary([
            'age_min' => 22, 'age_max' => 40, 'genders' => [2],
            'geo_locations' => ['regions' => [['key' => '1', 'name' => 'القاهرة']], 'cities' => [['name' => 'المنصورة', 'radius' => 25, 'distance_unit' => 'kilometer']], 'location_types' => ['home', 'recent']],
            'excluded_geo_locations' => ['regions' => [['name' => 'أسوان']]],
            'targeting_automation' => ['advantage_audience' => 1],
        ]);
        $this->assertSame(['القاهرة', 'المنصورة (+25 كم)'], $s['places']);
        $this->assertSame([22, 40, 'female', ['أسوان'], true], [$s['age_min'], $s['age_max'], $s['gender'], $s['excluded'], $s['advantage']]);
        $this->assertSame('all', Targeting::summary([])['gender']);
        $this->assertSame('all', Targeting::summary(['genders' => [1, 2]])['gender']);
    }

    public function test_sheet_id_only_from_google_sheets_links(): void
    {
        $id = str_repeat('aB3_', 8);
        $this->assertSame($id, SheetsClient::idFromUrl("https://docs.google.com/spreadsheets/d/$id/edit?gid=0#gid=0"));
        $this->assertSame($id, SheetsClient::idFromUrl("https://docs.google.com/spreadsheets/u/1/d/$id/edit"));
        $this->assertNull(SheetsClient::idFromUrl('https://example.com/x'));
    }

    public function test_scrubber_removes_every_secret_shape(): void
    {
        $token = 'EAAB'.str_repeat('x9', 30);
        $out = SecretScrubber::scrub("a=$token url?access_token=abc123&x=1 Authorization: Bearer zzz.yyy {\"access_token\":\"qwe\"} ya29.a0-b_c -----BEGIN PRIVATE KEY-----\\nMIIsecret\\n-----END PRIVATE KEY----- end");
        foreach ([$token, 'abc123', 'zzz.yyy', 'qwe', 'a0-b_c', 'MIIsecret'] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
        $this->assertStringContainsString('x=1', $out);
        $this->assertStringEndsWith('end', $out);
    }
}
