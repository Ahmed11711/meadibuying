<?php

namespace App\Services\Meta;

/** تحويل صف Insights من Meta لأعمدتنا. */
class InsightsParser
{
    public const CONVERSATION = 'onsite_conversion.messaging_conversation_started_7d';

    /** أول قيمة موجودة بالترتيب، من غير جمع لأنها بتتداخل. */
    public const PURCHASES = ['omni_purchase', 'purchase', 'onsite_conversion.purchase'];

    public const FIELDS = [
        'spend', 'impressions', 'reach', 'inline_link_clicks', 'actions',
        'video_thruplay_watched_actions', 'video_p25_watched_actions', 'video_p50_watched_actions',
        'video_p75_watched_actions', 'video_p100_watched_actions', 'video_avg_time_watched_actions',
    ];

    public const BREAKDOWN_FIELDS = ['spend', 'impressions', 'inline_link_clicks', 'actions', 'video_thruplay_watched_actions'];

    public static function counts(array $row): array
    {
        $actions = $row['actions'] ?? [];

        return [
            'spend' => round((float) ($row['spend'] ?? 0), 2),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'link_clicks' => (int) ($row['inline_link_clicks'] ?? 0),
            'conversations' => (int) (self::action($actions, self::CONVERSATION) ?? 0),
            'purchases' => (int) (self::purchases($actions) ?? 0),
            'video_3s' => self::int(self::action($actions, 'video_view')),
            'thruplays' => self::int(self::video($row, 'video_thruplay_watched_actions')),
        ];
    }

    public static function daily(array $row): array
    {
        return self::counts($row) + [
            'reach' => (int) ($row['reach'] ?? 0),
            'video_p25' => self::int(self::video($row, 'video_p25_watched_actions')),
            'video_p50' => self::int(self::video($row, 'video_p50_watched_actions')),
            'video_p75' => self::int(self::video($row, 'video_p75_watched_actions')),
            'video_p100' => self::int(self::video($row, 'video_p100_watched_actions')),
            'avg_watch' => self::video($row, 'video_avg_time_watched_actions'),
        ];
    }

    public static function purchases(array $actions): ?float
    {
        foreach (self::PURCHASES as $type) {
            if (($v = self::action($actions, $type)) !== null) {
                return $v;
            }
        }

        return null;
    }

    public static function action(array $stats, string $type): ?float
    {
        foreach ($stats as $s) {
            if (($s['action_type'] ?? null) === $type && isset($s['value'])) {
                return (float) $s['value'];
            }
        }

        return null;
    }

    /** حقول الفيديو قائمة AdsActionStats، والقيمة تحت video_view. */
    public static function video(array $row, string $field): ?float
    {
        $stats = $row[$field] ?? [];

        return self::action($stats, 'video_view') ?? (isset($stats[0]['value']) ? (float) $stats[0]['value'] : null);
    }

    private static function int(?float $v): ?int
    {
        return $v === null ? null : (int) $v;
    }
}
