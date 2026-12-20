<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Stable codes of the API's 4xx answers (#72), for the panel to translate
 * without depending on the wording of `message`. The reservation rules
 * keep theirs in BookingRuleViolation (SLOT_TAKEN, MONTHLY_LIMIT...).
 */
final class ApiErrorCode
{
    // Specific: thrown through HasErrorCode exceptions.

    /** A status change the current status does not allow (occurrence or reservation). */
    public const INVALID_STATUS_TRANSITION = 'INVALID_STATUS_TRANSITION';

    /** The occurrence is closed: no public reply nor information from the resident. */
    public const OCCURRENCE_CLOSED = 'OCCURRENCE_CLOSED';

    /** A reservation denied without a reason. */
    public const DENIAL_REASON_REQUIRED = 'DENIAL_REASON_REQUIRED';

    /** The X-Condo-Id header is missing or not a UUID. */
    public const CONDOMINIUM_HEADER_INVALID = 'CONDOMINIUM_HEADER_INVALID';

    /** The user has no active link to the condominium. */
    public const MEMBERSHIP_INVALID = 'MEMBERSHIP_INVALID';

    /** The link's role does not reach the panel route. */
    public const ROLE_INSUFFICIENT = 'ROLE_INSUFFICIENT';

    /** The condominium already created config('announcements.daily_announcements') announcements today (#17). */
    public const ANNOUNCEMENT_DAILY_LIMIT = 'ANNOUNCEMENT_DAILY_LIMIT';

    /** No active resident with a phone in the audience of the announcement (#17). */
    public const ANNOUNCEMENT_NO_RECIPIENTS = 'ANNOUNCEMENT_NO_RECIPIENTS';

    // Generic: by the kind of exception, or else by the status.

    /** A validation error: `errors` has the fields. */
    public const VALIDATION_FAILED = 'VALIDATION_FAILED';

    public const UNAUTHENTICATED = 'UNAUTHENTICATED';

    public const FORBIDDEN = 'FORBIDDEN';

    public const NOT_FOUND = 'NOT_FOUND';

    public const METHOD_NOT_ALLOWED = 'METHOD_NOT_ALLOWED';

    public const TOO_MANY_REQUESTS = 'TOO_MANY_REQUESTS';

    /** Any other 4xx. */
    public const CLIENT_ERROR = 'CLIENT_ERROR';

    private const BY_STATUS = [
        401 => self::UNAUTHENTICATED,
        403 => self::FORBIDDEN,
        404 => self::NOT_FOUND,
        405 => self::METHOD_NOT_ALLOWED,
        429 => self::TOO_MANY_REQUESTS,
    ];

    /** The code of an exception rendered with this 4xx status. */
    public static function for(Throwable $e, int $status): string
    {
        return match (true) {
            $e instanceof HasErrorCode => $e->errorCode(),
            $e instanceof ValidationException => self::VALIDATION_FAILED,
            default => self::BY_STATUS[$status] ?? self::CLIENT_ERROR,
        };
    }
}
