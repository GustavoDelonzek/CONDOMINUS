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

    /** Written by the management for itself: shown apart in the panel. */
    public function isInternal(): bool
    {
        return $this === self::INTERNAL_NOTE;
    }

    /**
     * Whether the resident may ever see it (#70). Internal notes are the
     * management's, and notification_* are the record of the notices,
     * whose failures carry details meant only for the panel.
     */
    public function isVisibleToResident(): bool
    {
        return ! in_array($this, [self::INTERNAL_NOTE, self::NOTIFICATION_SENT, self::NOTIFICATION_FAILED], true);
    }

    /** @return list<self> the types the resident may see */
    public static function visibleToResident(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type) => $type->isVisibleToResident()));
    }
}
