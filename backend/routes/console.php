<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Automatically re-sync and update Reddit university reviews every semester (January 1st and August 1st at 00:00)
Schedule::command('reviews:sync')
    ->cron('0 0 1 1,8 *')
    ->withoutOverlapping()
    ->runInBackground();
