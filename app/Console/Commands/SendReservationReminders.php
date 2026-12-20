<?php

namespace App\Console\Commands;

use App\Services\Reservations\ReservationReminder;
use Illuminate\Console\Command;

/** Reminds residents on WhatsApp of their reservation on the day before (#89). */
class SendReservationReminders extends Command
{
    protected $signature = 'reservations:remind';

    protected $description = 'Remind residents on WhatsApp of their confirmed reservations starting in 20h to 28h';

    public function handle(ReservationReminder $reminder): int
    {
        $this->info($reminder->sendDue().' reminder(s) queued.');

        return self::SUCCESS;
    }
}
