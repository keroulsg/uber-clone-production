<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Schedule::command('rides:release-scheduled')->everyMinute()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('rides:generate-recurring')->hourly()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('drivers:expiry-reminders')->dailyAt('09:00')->timezone('Africa/Cairo')->withoutOverlapping();
