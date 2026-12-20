<?php

namespace App\Services\Announcements;

use App\Bot\BotState;
use App\Models\AnnouncementRecipient;
use App\Models\BotConversation;
use App\Models\Membership;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The answer to an announcement in the bot (#17): "1" confirms the
 * reading, "SAIR" stops the announcements of the condominium.
 *
 * Done as the rating of an occurrence (#29, OccurrenceRating): before the
 * announcement goes, the person's conversation moves to ANNOUNCEMENT for
 * WAIT_HOURS (AnnouncementHandler). Anything else is not an answer and
 * the bot goes on as if nothing had been asked, so a "1" meant as a menu
 * option later on is still read as one.
 *
 * Only taken over when the person is not doing anything in the bot: no
 * task in progress, no question of the rating pending, and no message in
 * the last RECENT_MINUTES (someone looking at the menu would have their
 * "1" read as the confirmation). Otherwise open() says no and the sender
 * tries again later.
 */
class AnnouncementConfirmation
{
    public const WAIT_HOURS = 24;

    /** A conversation with a message this recent is not taken over. */
    public const RECENT_MINUTES = 5;

    /** Open conversations the wait may take over: no task, no question pending. */
    private const IDLE_STATES = [BotState::MENU, BotState::ANYTHING_ELSE, BotState::ANNOUNCEMENT];

    public const CONFIRMED = 'Leitura confirmada. Obrigado!';

    public const OPTED_OUT = "Pronto, você não vai mais receber comunicados do condomínio por aqui.\n"
        .'O atendimento continua: para ocorrências, reservas e falar com o síndico, envie *menu*.';

    /**
     * Opens the wait for the answer to this recipient's announcement, in
     * the caller's transaction. $phone is the number the person writes
     * from, as the bot keys conversations (JID digits). Returns whether
     * the bot waits; false when the person is busy in the bot.
     */
    public function open(AnnouncementRecipient $recipient, string $condominiumId, string $phone): bool
    {
        return DB::transaction(function () use ($recipient, $condominiumId, $phone) {
            // The conversation rows first, as the bot engine does.
            $open = BotConversation::open()
                ->where('condominium_id', $condominiumId)
                ->where('user_id', $recipient->user_id)
                ->orderByDesc('last_activity_at')
                ->lockForUpdate()
                ->get();

            $idle = [];
            foreach ($open as $conversation) {
                if ($conversation->isExpired()) {
                    $conversation->expire();

                    continue;
                }

                if (! $this->isIdle($conversation)) {
                    return false;
                }

                $idle[] = $conversation;
            }

            // Answers come from the number the person last wrote from.
            $phone = isset($idle[0]) ? $idle[0]->phone : $phone;
            foreach ($idle as $conversation) {
                $conversation->dismiss();
            }

            try {
                // A savepoint: a conversation opened meanwhile by a message wins.
                DB::transaction(function () use ($recipient, $condominiumId, $phone) {
                    $conversation = new BotConversation([
                        'condominium_id' => $condominiumId,
                        'user_id' => $recipient->user_id,
                        'unit_id' => null,
                        'phone' => $phone,
                        'state' => BotState::ANNOUNCEMENT,
                        'data' => ['recipient_id' => $recipient->id],
                    ]);
                    $conversation->expires_at = CarbonImmutable::now()->addHours(self::WAIT_HOURS);
                    $conversation->save();
                });
            } catch (UniqueConstraintViolationException) {
                return false;
            }

            return true;
        });
    }

    /** "1": the first answer counts. */
    public function confirm(AnnouncementRecipient $recipient): void
    {
        AnnouncementRecipient::whereKey($recipient->id)
            ->whereNull('confirmed_at')
            ->update(['confirmed_at' => now()]);
    }

    /** "SAIR": no more announcements from this condominium, on every link of the person here. */
    public function optOut(string $condominiumId, string $userId): void
    {
        Membership::withTrashed()
            ->where('condominium_id', $condominiumId)
            ->where('user_id', $userId)
            ->whereNull('announcements_opted_out_at')
            ->update(['announcements_opted_out_at' => now()]);
    }

    private function isIdle(BotConversation $conversation): bool
    {
        if ($conversation->flow !== null || ! collect(self::IDLE_STATES)->containsStrict($conversation->state)) {
            return false;
        }

        // An earlier wait nobody answered gives way at once.
        if ($conversation->getAttribute('state') === BotState::ANNOUNCEMENT && $conversation->message_count === 0) {
            return true;
        }

        // Activity just now (a message, or the menu shown after a task ended
        // or was cancelled): the person may be about to pick an option.
        return CarbonImmutable::parse($conversation->last_activity_at)->lte(CarbonImmutable::now()->subMinutes(self::RECENT_MINUTES));
    }
}
