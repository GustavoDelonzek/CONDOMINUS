<?php

namespace App\Console\Commands;

use App\Services\Reservations\ReservationLifecycleService;
use Illuminate\Console\Command;

/** Confirmed reservations whose period is over become completed (#42). */
class CompleteFinishedReservations extends Command
{
    protected $signature = 'reservations:complete';

    protected $description = 'Mark confirmed reservations whose period is over as completed';

    public function handle(ReservationLifecycleService $lifecycle): int
    {
        $this->info($lifecycle->completeFinished().' reservation(s) completed.');

        return self::SUCCESS;
    }
}
