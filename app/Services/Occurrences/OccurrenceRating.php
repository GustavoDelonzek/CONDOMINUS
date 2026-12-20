<?php

namespace App\Services\Occurrences;

use App\Bot\BotState;
use App\Bot\Handlers\OnboardingHandler;
use App\Enums\OccurrenceStatus;
use App\Models\BotConversation;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Rating of the service when the syndic resolves an occurrence (#29).
 *
 * The message telling the resident it was resolved also asks "Seu
 * problema foi resolvido? 1-Sim 2-Não". Once it is sent, the resident's
 * conversation moves to RATING_RESOLVED for WAIT_HOURS (RatingHandler):
 * "não" reopens the occurrence, "sim" asks for a score from 1 to 5 and,
 * for a low one, an optional comment. Anything else is not an answer and
 * the bot goes on as if nothing had been asked.
 *
 * Asked only when the bot can take the answer: the resident's WhatsApp
 * JID is known, they went through the onboarding and are not in the middle of a task (a "1" there would be
 * read as an option of the task). The pending question lives in the
 * database, in bot_conversations; rating_requested_at records it for the
 * response rate.
 */
class OccurrenceRating
{
    public const QUESTION = "Seu problema foi resolvido?\n1 - Sim\n2 - Não";

    public const WAIT_HOURS = 24;

    /**
     * Open conversations the question may take over: no task in progress.
     * The wait for "1" after an announcement (#17) gives way to it too.
     */
    private const IDLE_STATES = [BotState::MENU, BotState::ANYTHING_ELSE, BotState::RATING_RESOLVED, BotState::ANNOUNCEMENT];

    /**
     * Whether the message about this occurrence, just resolved, should ask.
     */
    public function canAsk(Occurrence $occurrence): bool
    {
        if ($occurrence->rated_at !== null || $occurrence->statusEnum() !== OccurrenceStatus::RESOLVED) {
            return false;
        }

        // The conversation is keyed by the number the resident writes from,
        // known only from the JID (#38): without it the answer is never matched.
        if (User::whereKey($occurrence->user_id)->value('wa_jid') === null) {
            return false;
        }

        // The answer comes through the bot: the same links it would use (see ProcessWhatsAppMessage).
        $memberships = Membership::where('user_id', $occurrence->user_id)
            ->where('condominium_id', $occurrence->condominium_id)
            ->where('is_active', true)
            ->whereNull('unit_disputed_at')
            ->get();

        if ($memberships->isEmpty() || OnboardingHandler::firstStep($memberships) !== null) {
            return false;
        }

        $open = $this->openConversation($occurrence)->first();

        return $open === null || $open->isExpired() || $this->isIdle($open);
    }

    /**
     * Once the question was sent: wait for the answer in a conversation
     * of its own. The resident's idle conversation, if any, gives way; one
     * with a task in progress keeps going and nothing is asked. $to is
     * where the message went (JID or digits). Returns whether it waits.
     */
    public function open(Occurrence $occurrence, string $to): bool
    {
        return DB::transaction(function () use ($occurrence, $to) {
            // The conversation row first, as the bot engine does.
            $open = $this->openConversation($occurrence)->lockForUpdate()->first();

            if ($open?->isExpired()) {
                $open->expire();
                $open = null;
            }

            if ($open && ! $this->isIdle($open)) {
                Log::info('Rating not asked: the resident is in the middle of a task', ['occurrence_id' => $occurrence->id]);

                return false;
            }

            $occurrence->refresh();
            if ($occurrence->trashed() || $occurrence->rated_at !== null || $occurrence->statusEnum() !== OccurrenceStatus::RESOLVED) {
                return false;
            }

            $phone = $open?->phone ?? explode('@', $to)[0];
            $open?->dismiss();

            try {
                // A savepoint: a conversation opened meanwhile by a message wins.
                DB::transaction(function () use ($occurrence, $phone) {
                    $conversation = new BotConversation([
                        'condominium_id' => $occurrence->condominium_id,
                        'user_id' => $occurrence->user_id,
                        'unit_id' => $occurrence->unit_id,
                        'phone' => $phone,
                        'state' => BotState::RATING_RESOLVED,
                        'data' => ['occurrence_id' => $occurrence->id],
                    ]);
                    $conversation->expires_at = CarbonImmutable::now()->addHours(self::WAIT_HOURS);
                    $conversation->save();
                });
            } catch (UniqueConstraintViolationException) {
                return false;
            }

            $occurrence->forceFill(['rating_requested_at' => now()])->save();

            return true;
        });
    }

    /** "Sim" to "Seu problema foi resolvido?". */
    public function confirmResolved(Occurrence $occurrence): void
    {
        $occurrence->forceFill(['resolution_confirmed' => true])->save();
    }

    /** The score, 1 to 5; a new one replaces the last. */
    public function rate(Occurrence $occurrence, int $score): void
    {
        $occurrence->forceFill(['rating' => $score, 'rated_at' => now()])->save();
    }

    public function comment(Occurrence $occurrence, string $comment): void
    {
        if ($occurrence->rating !== null) {
            $occurrence->forceFill(['rating_comment' => trim($comment)])->save();
        }
    }

    /** @return \Illuminate\Database\Eloquent\Builder<BotConversation> */
    private function openConversation(Occurrence $occurrence)
    {
        return BotConversation::open()
            ->where('condominium_id', $occurrence->condominium_id)
            ->where('user_id', $occurrence->user_id)
            ->orderByDesc('last_activity_at');
    }

    private function isIdle(BotConversation $conversation): bool
    {
        return $conversation->flow === null && in_array($conversation->state, self::IDLE_STATES, true);
    }
}
