<?php

namespace App\Enums;

use App\Support\StatusLabel;

/**
 * Lifecycle of an occurrence (#39). The only place that says which status
 * can follow which; OccurrenceService::transition() enforces it.
 *
 * resolved means "the syndic says it is solved"; resolved -> in_progress
 * is a reopening.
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

    public function label(): string
    {
        return StatusLabel::occurrence($this->value);
    }
}
