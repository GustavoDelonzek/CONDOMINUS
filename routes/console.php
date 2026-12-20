<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('bot:expire-conversations')->everyFiveMinutes()->withoutOverlapping();

// WhatsApp connection (#47): stores the state and e-mails the syndics when
// a connected instance stays down.
Schedule::command('whatsapp:health')->everyFiveMinutes()->withoutOverlapping();

// Reservation lifecycle (#42): a pending request does not hold the area
// past its deadline, and a confirmed one is completed after it ends.
Schedule::command('reservations:expire-pending')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('reservations:complete')->hourly()->withoutOverlapping();

// Reminder on the day before (#89): sent once per reservation, between
// 08:00 and 21:00 in the condominium's zone. The lock expires in 10
// minutes: a run killed midway must not hold back the day's reminders
// (the run is short and reminder_sent_at keeps it idempotent).
Schedule::command('reservations:remind')->hourly()->withoutOverlapping(10)->onOneServer();

// Announcements of the syndic (#17): sent one at a time, 20 to 45 s apart,
// between 08:00 and 20:00 and up to a daily limit per condominium. Every
// hour the sending of what is still pending starts again.
Schedule::command('announcements:send')->hourly()->withoutOverlapping(10)->onOneServer();

// Retention (#6): deletes the prunable models, today the bot messages
// older than config('privacy.message_log_retention_months').
Schedule::command('model:prune')->daily()->withoutOverlapping();

// Failed jobs keep the full payload (e.g. the WhatsApp number a message was
// sent to), outside the log masking (#6): keep them for 30 days only.
Schedule::command('queue:prune-failed --hours=720')->daily()->withoutOverlapping();
