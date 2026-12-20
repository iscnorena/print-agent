<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('jobs:expire')->daily()->withoutOverlapping();
Schedule::command('printers:watch')->everyMinute()->withoutOverlapping();
Schedule::command('cash:watch')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('translations:keep-windows')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('orders:follow-up')->everyFifteenMinutes()->withoutOverlapping();
// 04:30 Mexico time, after the nightly backup.
Schedule::command('files:purge')->dailyAt('10:30')->withoutOverlapping();
