<?php

namespace App\Enums;

use App\Support\StatusLabel;

/**
 * Lifecycle of an occurrence (#39). The only place that says which status
 * can follow which; OccurrenceService::transition() enforces it.
 *
 * resolved means "the syndic says it is solved"; resolved -> in_progress
 * is a reopening. Closing without going through the work (open -> resolved,
 * open -> closed, in_progress -> closed) needs a reason (#74).
 */
enum OccurrenceStatus: string
{
    case OPEN = 'open';
    case IN_PROGRESS = 'in_progress';
    case RESOLVED = 'resolved';
    case CLOSED = 'closed';

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::OPEN => [self::IN_PROGRESS, self::RESOLVED, self::CLOSED],
            self::IN_PROGRESS => [self::RESOLVED, self::CLOSED],
            self::RESOLVED => [self::IN_PROGRESS, self::CLOSED],
            self::CLOSED => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }

    /**
     * A direct close (#74): resolved or closed without the occurrence being
     * worked on first. The normal path, open -> in_progress -> resolved ->
     * closed, needs no reason.
     */
    public function requiresReasonTo(self $next): bool
    {
        return match ($this) {
            self::OPEN => in_array($next, [self::RESOLVED, self::CLOSED], true),
            self::IN_PROGRESS => $next === self::CLOSED,
            default => false,
        };
    }

    /**
     * The allowed transitions that need a reason (#74).
     *
     * @return list<self>
     */
    public function transitionsRequiringReason(): array
    {
        return array_values(array_filter($this->allowedTransitions(), fn (self $next) => $this->requiresReasonTo($next)));
    }

    public function label(): string
    {
        return StatusLabel::occurrence($this->value);
    }
}
