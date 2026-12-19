<?php

namespace App\Enums;

/**
 * Who caused an occurrence event (#39). The user, when there is one, is in
 * occurrence_events.actor_user_id.
 */
enum OccurrenceActor: string
{
    case RESIDENT = 'resident';
    case SYNDIC = 'syndic';
    case SYSTEM = 'system';
}
