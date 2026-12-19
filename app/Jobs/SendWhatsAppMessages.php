<?php

namespace App\Jobs;

use App\Contracts\WhatsAppProviderInterface;
use App\Enums\MessageStatus;
use App\Models\MessageLog;
use App\Services\WhatsApp\OutgoingMessage;
use App\Support\Phone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one or more WhatsApp messages in order (#36).
 *
 * The bot answers one resident message with several replies that must
 * arrive in order, so they travel in one job. A retry starts over and
 * skips the messages already logged as sent, so nothing is sent twice
 * and the order holds. When the job gives up, every message not yet sent
 * is logged as failed with the error.
 *
 * Errors the provider will keep returning (4xx other than 429, such as a
 * number that is not on WhatsApp) fail at once; the others are retried.
 */
class SendWhatsAppMessages implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> seconds before the 2nd and 3rd attempts */
    public array $backoff = [10, 30];

    /** Below the Redis queue's retry_after (90s), with the 10s HTTP timeout. */
    public int $timeout = 60;

    /**
     * @param  list<OutgoingMessage>  $messages
     */
    public function __construct(
        public readonly string $instance,
        public readonly array $messages,
    ) {}

    public function handle(WhatsAppProviderInterface $whatsapp): void
    {
        foreach ($this->messages as $message) {
            $log = $message->messageLogId ? MessageLog::find($message->messageLogId) : null;

            if ($log?->status === MessageStatus::SENT) {
                continue;
            }

            try {
                $providerId = $whatsapp->sendMessage($this->instance, $message->to, $message->text);
            } catch (RequestException $e) {
                if ($this->isPermanent($e)) {
                    $this->fail($e);

                    return;
                }

                throw $e;
            }

            // The message is already out: a failure to record it must not
            // make the job retry and send it again.
            try {
                $log?->update([
                    'status' => MessageStatus::SENT,
                    'provider_message_id' => $providerId,
                    'error' => null,
                ]);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Called by the queue after the last attempt, or by fail().
     */
    public function failed(?Throwable $e): void
    {
        Log::error('WhatsApp messages not sent', [
            'instance' => $this->instance,
            // Masked (#6): the logs never keep a full number.
            'to' => array_values(array_unique(array_map(fn (OutgoingMessage $m) => Phone::mask($m->to), $this->messages))),
            'error' => $e?->getMessage(),
        ]);

        $ids = array_filter(array_map(fn (OutgoingMessage $m) => $m->messageLogId, $this->messages));

        MessageLog::whereIn('id', $ids)
            ->where('status', '!=', MessageStatus::SENT->value)
            ->update([
                'status' => MessageStatus::FAILED,
                'error' => Str::limit($e ? class_basename($e).': '.$e->getMessage() : 'Unknown error', 1000),
            ]);
    }

    private function isPermanent(RequestException $e): bool
    {
        $status = $e->response->status();

        return $status >= 400 && $status < 500 && $status !== 429;
    }
}
