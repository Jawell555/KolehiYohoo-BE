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

// Automatically purge unconfirmed/orphaned Cloudinary uploads daily at 02:00
Schedule::command('cloudinary:cleanup-temp --days=1')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->runInBackground();

// Automatically purge documents for rejected institutions older than 30 days daily at 02:30
Schedule::command('institutions:cleanup-stale-docs --days=30')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->runInBackground();

// Schedule::call(function () {
//     \Illuminate\Support\Facades\Log::info('--- SCHEDULER HEARTBEAT TEST ---');
// })->everyMinute();
