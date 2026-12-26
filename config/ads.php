<?php

return [
    // توقيت العرض والجدولة. تواريخ أرقام Meta نفسها بتوقيت الحساب الإعلاني.
    'timezone' => env('DASHBOARD_TIMEZONE', 'Africa/Cairo'),
    'currency' => env('DASHBOARD_CURRENCY', 'EGP'),

    'meta' => [
        'base_url' => 'https://graph.facebook.com',
        'default_version' => env('META_DEFAULT_VERSION', 'v25.0'),

        // تواريخ إيقاف إصدارات Marketing API المعروفة، للتنبيه في صفحة الإعدادات فقط.
        'version_sunsets' => ['v24.0' => '2026-10-06', 'v25.0' => '2027-02-23'],

        // كل ساعة: آخر كام يوم. كل ليلة: 28 يوم لأن Meta بتعدّل الأرقام لحد 28 يوم.
        'hourly_days' => (int) env('META_HOURLY_DAYS', 3),
        'nightly_days' => (int) env('META_NIGHTLY_DAYS', 28),
        'backfill_days' => (int) env('META_BACKFILL_DAYS', 90),

        'page_size' => 200,
        'timeout' => 90,
        // Meta بترجّع الميزانية بأصغر وحدة للعملة. العملات دي مالهاش كسور.
        'zero_decimal_currencies' => ['CLP', 'COP', 'CRC', 'HUF', 'ISK', 'IDR', 'JPY', 'KRW', 'PYG', 'TWD', 'VND'],
    ],
];
