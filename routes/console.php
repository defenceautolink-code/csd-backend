<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/**
 * Daily automated cron schedule to dispatch customer Birthday & Anniversary greetings (Email + WhatsApp)
 * Temporarily set to 12:01 PM IST for testing (change back to '08:00' after testing)
 */
Schedule::command('leads:send-wishes')
    ->dailyAt('08:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/wishes-cron.log'));

