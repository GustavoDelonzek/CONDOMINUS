<?php

namespace App\Enums;

/**
 * Kind of a row in the occurrence timeline (#39).
 */
enum OccurrenceEventType: string
{
    case CREATED = 'created';
    case STATUS_CHANGED = 'status_changed';
    /** Answer the resident can see. */
    case PUBLIC_REPLY = 'public_reply';
    /** Note only the management sees. */
    case INTERNAL_NOTE = 'internal_note';
    /** Information added by the resident after opening (#28). */
    case RESIDENT_INFO = 'resident_info';
    case ATTACHMENT_ADDED = 'attachment_added';
    case NOTIFICATION_SENT = 'notification_sent';
    case NOTIFICATION_FAILED = 'notification_failed';

    public function isInternal(): bool
    {
        return $this === self::INTERNAL_NOTE;
    }
}
