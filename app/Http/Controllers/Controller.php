<?php

namespace App\Http\Controllers;

use App\Models\IntegrationSetting;
use App\Services\Meta\MetaSync;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

abstract class Controller
{
    /** نفس الفترة بتتطبق على Meta والشيت. الافتراضي آخر 7 أيام. */
    protected function range(Request $request, IntegrationSetting $s): array
    {
        $data = $request->validate(['since' => 'nullable|date_format:Y-m-d', 'until' => 'nullable|date_format:Y-m-d|after_or_equal:since']);
        $until = $data['until'] ?? MetaSync::today($s)->toDateString();
        $since = $data['since'] ?? CarbonImmutable::parse($until)->subDays(6)->toDateString();

        return [min($since, $until), $until];
    }
}
