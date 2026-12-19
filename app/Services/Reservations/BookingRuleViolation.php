<?php

namespace App\Services\Reservations;

use Illuminate\Http\JsonResponse;
use RuntimeException;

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

    /** Overlaps a pending or confirmed reservation. */
    public const SLOT_TAKEN = 'SLOT_TAKEN';

    public const MONTHLY_LIMIT = 'MONTHLY_LIMIT';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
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
