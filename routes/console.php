<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('rides:release-scheduled')->everyMinute()->withoutOverlapping();
Schedule::command('rides:generate-recurring')->hourly()->withoutOverlapping();
Schedule::command('drivers:expiry-reminders')->dailyAt('09:00')->timezone('Africa/Cairo')->withoutOverlapping();
Schedule::command('bonuses:award')->everyTenMinutes()->withoutOverlapping();
