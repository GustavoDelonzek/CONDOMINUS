<?php

namespace App\Console\Commands;

use App\Services\Reservations\ReservationLifecycleService;
use Illuminate\Console\Command;

/**
 * A pending reservation holds the period of the area (#10), so one the
 * syndic never decides would lock it for good. This expires it after
 * reservations.pending_expires_after_hours, or when its period starts
 * (#42).
 */
class ExpirePendingReservations extends Command
{
    protected $signature = 'reservations:expire-pending';

    protected $description = 'Expire pending reservations left without a decision';

    public function handle(ReservationLifecycleService $lifecycle): int
    {
        $this->info($lifecycle->expirePending().' reservation(s) expired.');

        return self::SUCCESS;
    }
}
