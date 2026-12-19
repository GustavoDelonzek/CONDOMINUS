<?php

namespace App\Jobs;

use App\Contracts\WhatsAppProviderInterface;
use App\Enums\MessageStatus;
use App\Enums\OccurrenceEventType;
use App\Http\Services\OccurrenceService;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Services\WhatsApp\OutgoingMessage;
use Throwable;

/**
 * Message to the resident about their occurrence (#16). Sent like any
 * other message (#36: retries, message_logs), and the outcome is written
 * to the occurrence's timeline, so the syndic sees whether the resident
 * was told.
 */
class SendOccurrenceNotification extends SendWhatsAppMessages
{
    /**
     * @param  list<string>  $triggerIds  timeline events the message is about
     */
    public function __construct(
        string $instance,
        OutgoingMessage $message,
        public readonly string $occurrenceId,
        public readonly array $triggerIds,
    ) {
        parent::__construct($instance, [$message]);
    }

    public function handle(WhatsAppProviderInterface $whatsapp): void
    {
        parent::handle($whatsapp);

        // A permanent error ends handle() without sending; failed() records it.
        if ($this->log()?->status === MessageStatus::SENT) {
            $this->record(true);
        }
    }

    public function failed(?Throwable $e): void
    {
        parent::failed($e);

        if ($this->log()?->status !== MessageStatus::SENT) {
            $this->record(false, $e ? class_basename($e).': '.$e->getMessage() : 'Unknown error');
        }
    }

    private function record(bool $sent, ?string $error = null): void
    {
        $occurrence = Occurrence::withTrashed()->find($this->occurrenceId);
        $logId = $this->messages[0]->messageLogId;

        // A retry after the event was written must not write it again.
        $alreadyRecorded = $occurrence?->events()
            ->whereIn('type', [OccurrenceEventType::NOTIFICATION_SENT, OccurrenceEventType::NOTIFICATION_FAILED])
            ->where('payload->message_log_id', $logId)
            ->exists();

        if (! $occurrence || $alreadyRecorded) {
            return;
        }

        app(OccurrenceService::class)->recordNotification(
            $occurrence,
            $sent,
            $this->triggerIds,
            $logId,
            $sent ? null : 'send_failed',
            $error === null ? null : mb_substr($error, 0, 1000),
        );
    }

    private function log(): ?MessageLog
    {
        $id = $this->messages[0]->messageLogId;

        return $id ? MessageLog::find($id) : null;
    }
}
