<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pending reservation expiry (#42)
    |--------------------------------------------------------------------------
    |
    | A pending reservation holds the period of the area. Without a decision
    | of the syndic it expires this many hours after it was requested, or
    | when its period starts, whichever comes first, so that a forgotten
    | request does not lock the area. The scheduler runs
    | reservations:expire-pending.
    |
    */

    'pending_expires_after_hours' => (int) env('RESERVATION_PENDING_EXPIRES_AFTER_HOURS', 48),

];
