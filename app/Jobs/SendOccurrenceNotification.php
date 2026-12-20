<?php

namespace App\Jobs;

use App\Contracts\WhatsAppProviderInterface;
use App\Enums\MessageStatus;
use App\Enums\OccurrenceEventType;
use App\Http\Services\OccurrenceService;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Services\Occurrences\OccurrenceRating;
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
     * The message asks "Seu problema foi resolvido?" (#29): once sent, the
     * bot waits for the answer. Not promoted: a job queued before it
     * existed unserializes with the default.
     */
    public bool $asksRating = false;

    /**
     * @param  list<string>  $triggerIds  timeline events the message is about
     */
    public function __construct(
        string $instance,
        OutgoingMessage $message,
        public readonly string $occurrenceId,
        public readonly array $triggerIds,
        bool $asksRating = false,
    ) {
        parent::__construct($instance, [$message]);
        $this->asksRating = $asksRating;
    }

    public function handle(WhatsAppProviderInterface $whatsapp): void
    {
        parent::handle($whatsapp);

        // A permanent error ends handle() without sending; failed() records it.
        if ($this->log()?->status === MessageStatus::SENT) {
            $this->record(true);
            $this->awaitRating();
        }
    }

    /** Only after it was sent: a resident who never saw the question is not waited for. */
    private function awaitRating(): void
    {
        $occurrence = $this->asksRating ? Occurrence::find($this->occurrenceId) : null;

        if ($occurrence) {
            app(OccurrenceRating::class)->open($occurrence, $this->messages[0]->to);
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
