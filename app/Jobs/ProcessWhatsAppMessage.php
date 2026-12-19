<?php

namespace App\Jobs;

use App\Bot\BotEngine;
use App\Bot\Input;
use App\Bot\Messages;
use App\Enums\MessageStatus;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\User;
use App\Services\WhatsApp\OutgoingMessage;
use App\Support\Phone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Receives one resident message from the webhook and hands it to the bot
 * engine (#43): finds the resident, logs the message, runs the engine
 * under a per-conversation lock and queues the replies (#36).
 */
class ProcessWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Not retried: handling the same resident message twice would repeat
     * its effects (a second occurrence or reservation). Webhook redelivery
     * is deduplicated before dispatch (#14), but a retry of this job would
     * not be. Replies are retried on their own, in SendWhatsAppMessages.
     */
    public int $tries = 1;

    /**
     * Seconds to wait for another message of the same conversation (#14).
     * Overridable with config('bot.lock_wait'), for tests.
     */
    public const LOCK_WAIT = 15;

    /** Times the message is queued again when the wait runs out. */
    public const LOCK_REQUEUES = 3;

    private ?string $userId = null;

    /** @var list<OutgoingMessage> replies to send once this message is handled */
    private array $outbox = [];

    public function __construct(
        private readonly array $messageData,
        private readonly string $condominiumId,
        private readonly string $instanceName,
        private readonly int $requeues = 0,
    ) {}

    public function handle(): void
    {
        try {
            // Two messages typed in a row may run on two workers: the second
            // waits for the first, so the conversation moves one step at a time.
            Cache::lock($this->lockKey(), 60)->block(config('bot.lock_wait', self::LOCK_WAIT), function () {
                try {
                    $this->process();
                } finally {
                    // Still holding the lock: these replies are queued before
                    // those of the next message.
                    $this->flushOutbox();
                }
            });
        } catch (LockTimeoutException $e) {
            // Nothing was done yet: try again later as a new job, since this
            // one is not retried. Gives up after a few rounds.
            if ($this->requeues >= self::LOCK_REQUEUES) {
                throw $e;
            }
            self::dispatch($this->messageData, $this->condominiumId, $this->instanceName, $this->requeues + 1)
                ->onQueue($this->queue)
                ->delay(5);
        }
    }

    /**
     * Replies leave in one job, in order, even if processing broke halfway:
     * the resident still gets what was already answered.
     */
    private function flushOutbox(): void
    {
        if ($this->outbox !== []) {
            SendWhatsAppMessages::dispatch($this->instanceName, $this->outbox)->onQueue('bot');
            $this->outbox = [];
        }
    }

    private function process(): void
    {
        $phone = $this->messageData['phone'];

        // Already handled: redelivered after the webhook dedup key expired (#14).
        $messageId = $this->messageData['message_id'] ?? null;
        if ($messageId && MessageLog::where('provider_message_id', $messageId)->exists()) {
            return;
        }

        $user = $this->findUser($phone);
        if (! $user) {
            $this->reply($phone, Messages::UNKNOWN_NUMBER);

            return;
        }

        $this->userId = $user->id;
        $input = new Input(
            $this->messageData['text'] ?? '',
            $this->messageData['type'] ?? 'text',
            $this->messageData['message_id'] ?? null,
        );
        $this->logInbound($phone, $input->forLog());

        $memberships = Membership::where('user_id', $user->id)
            ->where('condominium_id', $this->condominiumId)
            ->where('is_active', true)
            ->get();

        // No name in these answers: the number may not be the person's (#44).
        if ($memberships->isEmpty()) {
            $this->reply($phone, Messages::NO_MEMBERSHIP);

            return;
        }

        // Links the person said are not theirs wait for the syndic (#44).
        $memberships = $memberships->whereNull('unit_disputed_at')->values();
        if ($memberships->isEmpty()) {
            $this->reply($phone, Messages::UNIT_DISPUTED);

            return;
        }

        foreach (app(BotEngine::class)->handle($memberships, $phone, $input) as $text) {
            $this->reply($phone, $text);
        }
    }

    /**
     * Find the resident by the JID seen before, else by the canonical E.164
     * number, which tolerates JIDs without the ninth digit (#38). The JID is
     * stored on first contact so the next lookups use it directly.
     */
    private function findUser(string $phone): ?User
    {
        $jid = $this->messageData['jid'] ?? "{$phone}@s.whatsapp.net";

        $user = User::where('wa_jid', $jid)->first()
            ?? User::where('phone_number', Phone::fromWhatsApp($jid))->first();

        if ($user && $user->wa_jid !== $jid) {
            $user->forceFill(['wa_jid' => $jid])->save();
        }

        return $user;
    }

    /**
     * Queue a reply, logged when it goes to a known user. It is sent by
     * SendWhatsAppMessages after this message is handled (#36).
     */
    private function reply(string $phone, string $text): void
    {
        $this->outbox[] = $this->userId
            ? OutgoingMessage::logged($this->condominiumId, $this->userId, $phone, $text)
            : new OutgoingMessage($phone, $text);
    }

    private function logInbound(string $phone, string $text): void
    {
        MessageLog::create([
            'condominium_id' => $this->condominiumId,
            'user_id' => $this->userId,
            'phone_number' => $phone,
            'direction' => 'inbound',
            'status' => MessageStatus::RECEIVED,
            // Unique: a second line of defense against redelivery (#14).
            'provider_message_id' => $this->messageData['message_id'] ?? null,
            'content' => $text,
        ]);
    }

    private function lockKey(): string
    {
        return "bot:conversation:{$this->condominiumId}:{$this->messageData['phone']}";
    }
}
