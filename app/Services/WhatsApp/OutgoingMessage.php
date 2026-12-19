<?php

namespace App\Services\WhatsApp;

use App\Enums\MessageStatus;
use App\Models\MessageLog;

/**
 * One message for SendWhatsAppMessages. When it belongs to a known user it
 * has a message_logs row, created as queued before the job runs and updated
 * after the provider answers (#36).
 */
final class OutgoingMessage
{
    public function __construct(
        public readonly string $to,
        public readonly string $text,
        public readonly ?string $messageLogId = null,
    ) {}

    /**
     * A message to a known user, logged as queued. $reservationId ties a
     * notice about a reservation to it (#16).
     */
    public static function logged(string $condominiumId, string $userId, string $to, string $text, ?string $reservationId = null): self
    {
        $log = MessageLog::create([
            'condominium_id' => $condominiumId,
            'user_id' => $userId,
            'reservation_id' => $reservationId,
            'phone_number' => $to,
            'direction' => 'outbound',
            'status' => MessageStatus::QUEUED,
            'content' => $text,
        ]);

        return new self($to, $text, $log->id);
    }
}
