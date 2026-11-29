<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('jobs:expire')->daily()->withoutOverlapping();
Schedule::command('orders:follow-up')->everyFifteenMinutes()->withoutOverlapping();
