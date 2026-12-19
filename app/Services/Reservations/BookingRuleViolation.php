<?php

namespace App\Services\Reservations;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/**
 * A reservation refused by the rules of its area (#41). The code says
 * which rule; the message is in Portuguese, for the panel. The bot words
 * its own answer from the code.
 */
final class BookingRuleViolation extends RuntimeException
{
    /** The area is inactive. */
    public const AREA_INACTIVE = 'AREA_INACTIVE';

    /** Start and end are not one of the area's periods. */
    public const INVALID_SLOT = 'INVALID_SLOT';

    public const ADVANCE_TOO_SHORT = 'ADVANCE_TOO_SHORT';

    public const ADVANCE_TOO_LONG = 'ADVANCE_TOO_LONG';

    /** Overlaps a pending or confirmed reservation, or a block of the area. */
    public const SLOT_TAKEN = 'SLOT_TAKEN';

    public const MONTHLY_LIMIT = 'MONTHLY_LIMIT';

    /** The resident cancels a confirmed reservation too close to its start (#42). */
    public const CANCEL_TOO_LATE = 'CANCEL_TOO_LATE';

    /** The reservation is not the resident's, or no longer cancelable (#42). */
    public const NOT_CANCELABLE = 'NOT_CANCELABLE';

    public function __construct(public readonly string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    /** 422 in the shape of a validation error, plus the code. */
    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->reason,
            'errors' => ['start_time' => [$this->getMessage()]],
        ], 422);
    }
}
