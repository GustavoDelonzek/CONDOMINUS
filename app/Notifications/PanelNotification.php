<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Something that happened in a condominium, for the bell of the panel
 * (FRONTEND#58). Stored only (database notifications, PanelDatabaseChannel),
 * never sent anywhere: WhatsApp warnings to the syndic stay where they
 * are (#51, #84).
 *
 * The title and the summary are written when it happens, in Portuguese,
 * like the WhatsApp messages: a notification tells what happened then,
 * not the current state. The panel picks the icon, the action label and
 * the address from kind and subject.
 */
class PanelNotification extends Notification
{
    use Queueable;

    public const OCCURRENCE_CREATED = 'occurrence_created';

    public const OCCURRENCE_RESIDENT_REPLIED = 'occurrence_resident_replied';

    public const RESERVATION_REQUESTED = 'reservation_requested';

    public const RESERVATION_COMPLETED = 'reservation_completed';

    public const RESERVATION_CANCELED = 'reservation_canceled';

    public const ANNOUNCEMENT_SENT = 'announcement_sent';

    /**
     * @param  array{type: string, id: string, protocol?: string|null}  $subject  what the action opens
     * @param  array<string, mixed>  $extra  numbers the panel may show (e.g. sent and total of an announcement)
     */
    public function __construct(
        public readonly string $condominiumId,
        public readonly string $kind,
        public readonly string $title,
        public readonly string $body,
        public readonly array $subject,
        public readonly array $extra = [],
    ) {}

    /** @return list<class-string> */
    public function via(object $notifiable): array
    {
        return [PanelDatabaseChannel::class];
    }

    public function databaseType(object $notifiable): string
    {
        return $this->kind;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'title' => $this->title,
            'body' => $this->body,
            'subject' => $this->subject,
            ...($this->extra === [] ? [] : ['extra' => $this->extra]),
        ];
    }
}
