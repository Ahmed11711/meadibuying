<?php

use App\Services\Meta\SyncPlanner;
use Illuminate\Support\Facades\Schedule;

$tz = config('ads.timezone');

Schedule::call(fn () => app(SyncPlanner::class)->start('hourly'))
    ->name('meta-hourly')->cron('0 0-3,5-23 * * *')->timezone($tz)->withoutOverlapping();

// أرقام Meta بتتعدل لحد 28 يوم، فبنعيدها كل ليلة ومعاها المؤرشف والمحذوف.
Schedule::call(fn () => app(SyncPlanner::class)->start('nightly'))
    ->name('meta-nightly')->dailyAt('04:00')->timezone($tz)->withoutOverlapping();

Schedule::command('queue:prune-failed --hours=168')->daily();
