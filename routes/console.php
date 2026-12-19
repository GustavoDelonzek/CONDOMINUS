<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('bot:expire-conversations')->everyFiveMinutes()->withoutOverlapping();

// Reservation lifecycle (#42): a pending request does not hold the area
// past its deadline, and a confirmed one is completed after it ends.
Schedule::command('reservations:expire-pending')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('reservations:complete')->hourly()->withoutOverlapping();

// Retention (#6): deletes the prunable models, today the bot messages
// older than config('privacy.message_log_retention_months').
Schedule::command('model:prune')->daily()->withoutOverlapping();
