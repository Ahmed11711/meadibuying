<?php

namespace App\Services\Dashboard;

/** تلخيص استهداف Ad Set (السن والنوع والأماكن) حسب صفحة Basic Targeting. */
class Targeting
{
    public static function summary(array $t): array
    {
        $genders = $t['genders'] ?? [];

        return [
            'age_min' => (int) ($t['age_min'] ?? 18),
            // 65 معناها 65 فأكتر
            'age_max' => (int) ($t['age_max'] ?? 65),
            'gender' => count($genders) === 1 ? ((int) $genders[0] === 1 ? 'male' : 'female') : 'all',
            'places' => self::places($t['geo_locations'] ?? []),
            'excluded' => self::places($t['excluded_geo_locations'] ?? []),
            // مع Advantage+ السن والنوع اقتراح لـ Meta مش حد صارم.
            'advantage' => (int) ($t['targeting_automation']['advantage_audience'] ?? 0) === 1,
        ];
    }

    private static function places(array $geo): array
    {
        $out = [];
        foreach ($geo['countries'] ?? [] as $code) {
            $out[] = class_exists(\Locale::class) ? (\Locale::getDisplayRegion("-$code", 'ar') ?: $code) : $code;
        }
        foreach ($geo as $type => $items) {
            if (in_array($type, ['countries', 'location_types'], true) || ! is_array($items)) {
                continue;
            }
            foreach ($items as $i) {
                if (! is_array($i)) {
                    $out[] = (string) $i;

                    continue;
                }
                $name = $i['name'] ?? $i['address_string'] ?? (isset($i['latitude'], $i['longitude']) ? "{$i['latitude']}, {$i['longitude']}" : ($i['key'] ?? ''));
                $radius = empty($i['radius']) ? '' : ' (+'.(float) $i['radius'].' '.(($i['distance_unit'] ?? 'mile') === 'kilometer' ? 'كم' : 'ميل').')';
                $out[] = $name.$radius;
            }
        }

        return array_values(array_filter($out));
    }
}
