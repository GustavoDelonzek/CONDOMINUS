<?php

namespace App\Enums;

use App\Support\StatusLabel;

/**
 * Lifecycle of a reservation (#42). The only place that says which status
 * can follow which; ReservationLifecycleService::transition() enforces it.
 *
 * pending   -> confirmed | denied (reason required) | canceled | expired (scheduler)
 * confirmed -> canceled | completed (scheduler, after the end)
 * blocked   -> canceled (the syndic lifts the block)
 *
 * pending, confirmed and blocked hold the period of the area: the
 * exclusion constraint reservations_no_overlap (#10) covers exactly them.
 */
enum ReservationStatus: string
{
    case PENDING = 'pending';
    case CONFIRMED = 'confirmed';
    case DENIED = 'denied';
    case CANCELED = 'canceled';
    case COMPLETED = 'completed';
    case EXPIRED = 'expired';
    case BLOCKED = 'blocked';

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PENDING => [self::CONFIRMED, self::DENIED, self::CANCELED, self::EXPIRED],
            self::CONFIRMED => [self::CANCELED, self::COMPLETED],
            self::BLOCKED => [self::CANCELED],
            self::DENIED, self::CANCELED, self::COMPLETED, self::EXPIRED => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    /** Whether it holds the period of the area. */
    public function holdsPeriod(): bool
    {
        return in_array($this, self::holding(), true);
    }

    /** @return list<self> the statuses that hold the period of the area */
    public static function holding(): array
    {
        return [self::PENDING, self::CONFIRMED, self::BLOCKED];
    }

    /**
     * @param  list<self>  $statuses
     * @return list<string>
     */
    public static function values(array $statuses): array
    {
        return array_map(fn (self $status) => $status->value, $statuses);
    }

    public function label(): string
    {
        return StatusLabel::reservation($this->value);
    }
}
