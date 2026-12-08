<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Collections are opt-in, saved per brand and bank in the dashboard.
// Discovery is queued as each collected answer completes.
Schedule::command('geovis:run-schedules')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(120);

Schedule::command('geovis:suggest-competitors')
    ->dailyAt('03:45')
    ->onOneServer()
    ->withoutOverlapping(120);

/**
 * Scheduled insight reports (P6): weekly on Monday 06:00 (the previous
 * full Mon–Sun week), monthly on the 1st at 06:00 (the previous calendar
 * month). Email delivery is deferred — reports are read in-app and
 * exported via the API.
 */
Schedule::command('geovis:reports:generate --type=weekly')
    ->weeklyOn(1, '06:00')
    ->onOneServer()
    ->withoutOverlapping(120);

Schedule::command('geovis:reports:generate --type=monthly')
    ->monthlyOn(1, '06:00')
    ->onOneServer()
    ->withoutOverlapping(120);
