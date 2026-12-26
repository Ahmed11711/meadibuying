<?php

use App\Models\IntegrationSetting;
use App\Services\Meta\SyncPlanner;
use App\Services\Sales\SheetSync;
use Illuminate\Support\Facades\Schedule;

$tz = config('ads.timezone');

Schedule::call(fn () => app(SyncPlanner::class)->start('hourly'))
    ->name('meta-hourly')->cron('0 0-3,5-23 * * *')->timezone($tz)->withoutOverlapping();

// أرقام Meta بتتعدل لحد 28 يوم، فبنعيدها كل ليلة ومعاها المؤرشف والمحذوف.
Schedule::call(fn () => app(SyncPlanner::class)->start('nightly'))
    ->name('meta-nightly')->dailyAt('04:00')->timezone($tz)->withoutOverlapping();

// الشيت بيتقري كل 10 دقايق، ومش محتاج queue.
Schedule::call(fn () => app(SheetSync::class)->run())
    ->name('sheet-sync')->everyTenMinutes()->when(fn () => SheetSync::ready(IntegrationSetting::current()))->withoutOverlapping();

Schedule::command('queue:prune-failed --hours=168')->daily();
