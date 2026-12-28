<?php

namespace App\Services\Meta;

/** باقي مؤشرات Ads Manager القابلة للجمع. منفصلة عن InsightsParser عشان لو Meta رفضت حقل فيها المزامنة الأساسية متقفش. */
class ExtrasParser
{
    /** عمودنا => أنواع الـ action بالأولوية. أول واحد موجود بيتاخد من غير جمع، لأنها بتتداخل. */
    private const ACTIONS = [
        'reactions' => ['post_reaction'],
        'comments' => ['comment'],
        'shares' => ['post'],
        'saves' => ['onsite_conversion.post_save'],
        'page_likes' => ['like'],
        'landing_views' => ['omni_landing_page_view', 'landing_page_view'],
        'new_contacts' => ['onsite_conversion.messaging_first_reply'],
        'leads' => ['lead'],
        'content_views' => ['omni_view_content', 'view_content'],
        'add_to_cart' => ['omni_add_to_cart', 'add_to_cart'],
        'checkouts' => ['omni_initiated_checkout', 'initiate_checkout'],
        'registrations' => ['omni_complete_registration', 'complete_registration'],
    ];

    /** عمودنا => حقل الفيديو. */
    private const VIDEO = [
        'video_plays' => 'video_play_actions',
        'video_2s' => 'video_continuous_2_sec_watched_actions',
        'video_30s' => 'video_30_sec_watched_actions',
        'video_p95' => 'video_p95_watched_actions',
    ];

    public const COLUMNS = [
        'clicks', 'outbound_clicks', 'post_engagement', 'purchase_value',
        'video_plays', 'video_2s', 'video_30s', 'video_p95',
        'reactions', 'comments', 'shares', 'saves', 'page_likes', 'landing_views', 'new_contacts',
        'leads', 'content_views', 'add_to_cart', 'checkouts', 'registrations',
    ];

    public const RANKINGS = ['quality_ranking', 'engagement_rate_ranking', 'conversion_rate_ranking'];

    private const BASE = ['clicks', 'outbound_clicks', 'inline_post_engagement', 'actions', 'action_values'];

    /** @return list<string> */
    public static function fields(bool $video): array
    {
        return [...self::BASE, ...($video ? array_values(self::VIDEO) : [])];
    }

    /** video = false: حقول الفيديو ما اتطلبتش، فبتفضل null مش صفر. */
    public static function daily(array $row, bool $video): array
    {
        $first = function (array $stats, array $types): float {
            foreach ($types as $t) {
                if (($v = InsightsParser::action($stats, $t)) !== null) {
                    return $v;
                }
            }

            return 0;
        };
        $out = [
            'clicks' => (int) ($row['clicks'] ?? 0),
            'outbound_clicks' => (int) $first($row['outbound_clicks'] ?? [], ['outbound_click']),
            'post_engagement' => (int) ($row['inline_post_engagement'] ?? 0),
            'purchase_value' => round($first($row['action_values'] ?? [], InsightsParser::PURCHASES), 2),
        ];
        foreach (self::VIDEO as $column => $field) {
            $out[$column] = $video ? (int) InsightsParser::video($row, $field) : null;
        }
        foreach (self::ACTIONS as $column => $types) {
            $out[$column] = (int) $first($row['actions'] ?? [], $types);
        }

        return $out;
    }
}
