<?php

namespace App\Enums;

/**
 * Where an announcement stands for one person (#17).
 *
 * pending   -> sent (handed to the reliable sending, #36) | failed | opted_out
 * sent      -> failed, as the panel sees it, when its message_logs row failed
 *
 * opted_out: the person answered "SAIR" to an earlier announcement.
 */
enum AnnouncementRecipientStatus: string
{
    case PENDING = 'pending';
    case SENT = 'sent';
    case FAILED = 'failed';
    case OPTED_OUT = 'opted_out';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
