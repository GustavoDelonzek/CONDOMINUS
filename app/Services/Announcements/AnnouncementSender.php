<?php

namespace App\Services\Announcements;

use App\Enums\AnnouncementRecipientStatus;
use App\Jobs\SendWhatsAppMessages;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\Condominium;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Notifications\PanelNotifier;
use App\Services\WhatsApp\OutgoingMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Gradual sending of the announcements of a condominium (#17), one
 * person at a time, to lower the risk of a ban of the number (#5).
 *
 * SendAnnouncements calls sendNext() and runs again after the seconds it
 * returns: 20 to 45, drawn at random, after a message. One chain per
 * condominium (the job is unique by it), so two announcements at once do
 * not double the pace. It stops outside SEND_FROM..SEND_UNTIL in the
 * condominium's zone and once config('announcements.daily_messages') went
 * out today; announcements:send, every hour, starts it again.
 *
 * Each message goes through the reliable sending (#36), on the
 * notifications queue. Before it, the bot starts waiting for "1" or
 * "SAIR" (AnnouncementConfirmation). A person in the middle of something
 * in the bot is tried again DEFER_MINUTES later; after DEFER_LIMIT_MINUTES
 * the announcement goes without asking for the confirmation, which the
 * bot could not take.
 */
class AnnouncementSender
{
    /** Local times between which announcements may be sent (both included). */
    public const SEND_FROM = '08:00';

    public const SEND_UNTIL = '20:00';

    /** Seconds between two messages of a condominium, drawn at random. */
    public const MIN_GAP_SECONDS = 20;

    public const MAX_GAP_SECONDS = 45;

    public const DEFER_MINUTES = 5;

    public const DEFER_LIMIT_MINUTES = 60;

    /** Recipients looked at in one run before giving up for now (skipped or busy ones). */
    private const CANDIDATES_PER_RUN = 25;

    public function __construct(
        private readonly AnnouncementAudience $audience,
        private readonly AnnouncementConfirmation $confirmation,
        private readonly PanelNotifier $notifier,
    ) {}

    /**
     * Sends the next message due in the condominium, if any. Returns the
     * seconds until the next run, or null when there is nothing to do
     * until announcements:send runs again.
     */
    public function sendNext(string $condominiumId): ?int
    {
        $condominium = Condominium::find($condominiumId);
        if (! $condominium) {
            return null;
        }

        $timezone = $condominium->timezone ?? 'America/Sao_Paulo';
        $now = CarbonImmutable::now();

        if (! self::isSendingTime($now, $timezone) || ! $this->pending($condominiumId)->exists()) {
            return null;
        }

        if ($this->sentToday($condominiumId, $now, $timezone) >= (int) config('announcements.daily_messages')) {
            return null;
        }

        // A dispatch while a step was running (the unique lock is released
        // when it starts) runs a second step at once: keep the gap anyway.
        $lastSentAt = $this->lastSentAt($condominiumId);
        if ($lastSentAt !== null) {
            $since = (int) floor($lastSentAt->diffInSeconds($now, false));
            if ($since < self::MIN_GAP_SECONDS) {
                return self::MIN_GAP_SECONDS - max(0, $since);
            }
        }

        $instanceName = WhatsappInstance::where('condominium_id', $condominiumId)->value('instance_id');
        if (! $instanceName) {
            // Left pending: a later run sends, once an instance is there.
            Log::warning('Announcements not sent: condominium has no WhatsApp instance', ['condominium_id' => $condominiumId]);

            return null;
        }

        for ($i = 0; $i < self::CANDIDATES_PER_RUN; $i++) {
            $result = DB::transaction(fn () => $this->sendOne($condominiumId, $instanceName));

            // The next run stops at once if nobody is left.
            if ($result === 'sent') {
                return random_int(self::MIN_GAP_SECONDS, self::MAX_GAP_SECONDS);
            }

            if ($result === 'none') {
                break;
            }
        }

        return $this->untilNextDue($condominiumId);
    }

    /** Whether $now, in $timezone, is between SEND_FROM and SEND_UNTIL. */
    public static function isSendingTime(CarbonImmutable $now, string $timezone): bool
    {
        $time = $now->setTimezone($timezone)->format('H:i');

        return $time >= self::SEND_FROM && $time <= self::SEND_UNTIL;
    }

    /**
     * *Comunicado do condomínio*
     * *Falta de água*
     * Amanhã, das 8h às 12h.
     *
     * Responda 1 para confirmar a leitura.
     * Para não receber mais comunicados, envie PARAR.
     *
     * "Responda 1" only when the bot waits for the answer; PARAR is a
     * global command of the bot and works at any time (BotEngine).
     */
    public static function text(Announcement $announcement, bool $asksConfirmation): string
    {
        $text = "*Comunicado do condomínio*\n*{$announcement->title}*\n{$announcement->body}\n";

        return $text.($asksConfirmation ? "\nResponda 1 para confirmar a leitura." : '')
            ."\nPara não receber mais comunicados, envie PARAR.";
    }

    /**
     * Takes the next due recipient (locked, so a second chain skips it)
     * and sends, defers or skips it.
     *
     * @return 'sent'|'deferred'|'skipped'|'none'
     */
    private function sendOne(string $condominiumId, string $instanceName): string
    {
        $now = CarbonImmutable::now();

        /** @var AnnouncementRecipient|null $recipient */
        $recipient = $this->pending($condominiumId)
            ->where(fn ($query) => $query->whereNull('deferred_until')->orWhere('deferred_until', '<=', $now))
            ->orderBy('created_at')
            ->orderBy('id')
            ->lock('for update skip locked')
            ->first();

        if (! $recipient) {
            return 'none';
        }

        $announcement = Announcement::findOrFail($recipient->announcement_id);
        $user = User::find($recipient->user_id);

        if ($this->audience->optedOut($condominiumId, [$recipient->user_id]) !== []) {
            $recipient->update(['status' => AnnouncementRecipientStatus::OPTED_OUT]);
            $this->notifier->announcementProgress($announcement);

            return 'skipped';
        }

        // Left the condominium, lost the phone or the unit since it was created.
        if (! $user || ! $user->phone_number || ! $this->audience->includes($announcement, $recipient->user_id)) {
            $recipient->update(['status' => AnnouncementRecipientStatus::FAILED, 'error' => 'not_eligible']);
            $this->notifier->announcementProgress($announcement);

            return 'skipped';
        }

        // The JID seen on WhatsApp if known; else the number without "+".
        $to = $user->wa_jid ?? ltrim($user->phone_number, '+');
        // The bot keys the wait by the number the person writes from, known
        // only from the JID (#38, as OccurrenceRating::canAsk): without it
        // the "1" or "SAIR" would never be matched, so nothing is asked.
        $canAsk = $user->wa_jid !== null;
        $asks = $canAsk && $this->confirmation->open($recipient, $condominiumId, explode('@', $to)[0]);
        $firstAttempt = $recipient->first_attempt_at ?? $now;

        if ($canAsk && ! $asks && $firstAttempt->addMinutes(self::DEFER_LIMIT_MINUTES)->isAfter($now)) {
            $recipient->update([
                'first_attempt_at' => $firstAttempt,
                'deferred_until' => $now->addMinutes(self::DEFER_MINUTES),
            ]);

            return 'deferred';
        }

        $message = OutgoingMessage::logged($condominiumId, $user->id, $to, self::text($announcement, $asks));

        $recipient->update([
            'status' => AnnouncementRecipientStatus::SENT,
            'message_log_id' => $message->messageLogId,
            'confirmation_requested' => $asks,
            'first_attempt_at' => $firstAttempt,
            'deferred_until' => null,
            'sent_at' => $now,
        ]);

        SendWhatsAppMessages::dispatch($instanceName, [$message])
            ->onQueue('notifications')
            ->afterCommit();

        // The last one out: the bell tells how many it reached (FRONTEND#58).
        $this->notifier->announcementProgress($announcement);

        return 'sent';
    }

    /** Seconds until the first deferred recipient is due, at least the gap; null when none is pending. */
    private function untilNextDue(string $condominiumId): ?int
    {
        $next = $this->pending($condominiumId)->min('deferred_until');

        if (! $this->pending($condominiumId)->exists()) {
            return null;
        }

        $seconds = $next === null ? 0 : CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse($next), false);

        return max(self::MIN_GAP_SECONDS, (int) ceil($seconds));
    }

    /** @return \Illuminate\Database\Eloquent\Builder<AnnouncementRecipient> */
    private function pending(string $condominiumId)
    {
        return AnnouncementRecipient::query()
            ->where('status', AnnouncementRecipientStatus::PENDING->value)
            ->whereIn('announcement_id', Announcement::query()->where('condominium_id', $condominiumId)->select('id'));
    }

    /** When the condominium's last announcement message was handed to the sending. */
    private function lastSentAt(string $condominiumId): ?CarbonImmutable
    {
        $last = AnnouncementRecipient::query()
            ->whereIn('announcement_id', Announcement::query()->where('condominium_id', $condominiumId)->select('id'))
            ->max('sent_at');

        return $last === null ? null : CarbonImmutable::parse($last);
    }

    /** Messages of announcements handed to the sending today, in the condominium's zone. */
    private function sentToday(string $condominiumId, CarbonImmutable $now, string $timezone): int
    {
        return AnnouncementRecipient::query()
            ->whereIn('announcement_id', Announcement::query()->where('condominium_id', $condominiumId)->select('id'))
            ->where('sent_at', '>=', $now->setTimezone($timezone)->startOfDay()->utc())
            ->count();
    }
}
