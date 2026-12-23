<?php

namespace App\Bot;

use App\Bot\Handlers\AnnouncementHandler;
use App\Bot\Handlers\AnythingElseHandler;
use App\Bot\Handlers\MenuHandler;
use App\Bot\Handlers\MyRequestsHandler;
use App\Bot\Handlers\OccurrenceHandler;
use App\Bot\Handlers\OnboardingHandler;
use App\Bot\Handlers\RatingHandler;
use App\Bot\Handlers\ReservationHandler;
use App\Bot\Handlers\StateHandler;
use App\Bot\Handlers\SyndicMessageHandler;
use App\Bot\Handlers\UnitChoiceHandler;
use App\Models\BotConversation;
use App\Models\Membership;
use App\Models\Unit;
use App\Services\Announcements\AnnouncementConfirmation;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The WhatsApp bot's conversation engine (#43). Finds or opens the
 * conversation of a number in a condominium, handles the global commands,
 * hands the message to the handler of the current state and applies the
 * Transition it returns. Returns the replies; sending them is the
 * caller's job.
 *
 * Callers serialize messages of the same conversation (see
 * ProcessWhatsAppMessage): the engine reads, then writes, the open row.
 */
class BotEngine
{
    /** Cancel the task and go back to the menu (#34). */
    private const MENU_COMMANDS = ['0', 'menu', 'cancelar', 'sair', 'inicio'];

    private const BACK_COMMANDS = ['voltar'];

    /** "Falar com o síndico" (#12), from anywhere. */
    private const HANDOFF_COMMANDS = ['atendente', 'sindico', 'humano'];

    /**
     * Stop the announcements of the condominium (#17), at any time: the
     * message tells people to send it, maybe days later. The task in
     * progress, if any, goes on.
     */
    private const ANNOUNCEMENT_OPT_OUT_COMMANDS = ['parar', 'parar comunicados'];

    /**
     * Steps before the menu: a global command or a media message asks the
     * question again. Onboarding (#44) shows nothing before its answers.
     */
    private const BEFORE_MENU = [BotState::UNIT_CONFIRM, BotState::PRIVACY_NOTICE, BotState::UNIT_CHOICE];

    /**
     * @param  Collection<int, Membership>  $memberships  the user's active memberships in one condominium
     * @return list<string>
     */
    public function handle(Collection $memberships, string $phone, Input $input): array
    {
        $first = $memberships->first();

        return DB::transaction(function () use ($memberships, $first, $phone, $input) {
            $context = new BotContext($first->condominium_id);
            $conversation = $this->openConversation($first->condominium_id, $phone);

            if (! $conversation) {
                $conversation = $this->start($memberships, $phone);
                if ($conversation->wasRecentlyCreated) {
                    return $this->greeting($conversation, $input);
                }
            }

            // A question the bot asked on its own (#29) reads every message
            // first: what is not an answer is let go of, commands included.
            $transition = $conversation->state->letsGoOfOtherMessages()
                ? $this->handlerFor($conversation->state)->handle($conversation, $input, $context)
                : ($this->command($conversation, $input, $context)
                    ?? $this->media($conversation, $input)
                    ?? $this->handlerFor($conversation->state)->handle($conversation, $input, $context));

            // Not an answer: on as if the question had not been asked.
            if ($transition->letGo) {
                $conversation->dismiss();

                return $this->greeting($this->start($memberships, $phone), $input);
            }

            $this->apply($conversation, $transition);

            return $transition->messages;
        });
    }

    /**
     * The open conversation of this number here, if any. One left idle is
     * closed as abandoned and does not count.
     */
    private function openConversation(string $condominiumId, string $phone): ?BotConversation
    {
        // The row lock backs the job's cache lock: if that one is lost,
        // two workers still take turns here.
        $conversation = BotConversation::open()
            ->where('condominium_id', $condominiumId)
            ->where('phone', $phone)
            ->lockForUpdate()
            ->first();

        if ($conversation?->isExpired()) {
            $conversation->expire();

            return null;
        }

        return $conversation;
    }

    /**
     * Open a conversation for the first message, counting it. It starts at
     * the onboarding (#44) while the unit is not confirmed or the privacy
     * notice not acknowledged; then at the menu, or at the unit question
     * when the resident has more than one unit here. If another worker opened one in the meantime (only when
     * the cache lock was lost), return that one, for the message to be
     * handled in it.
     *
     * @param  Collection<int, Membership>  $memberships
     */
    private function start(Collection $memberships, string $phone): BotConversation
    {
        // Units still in place: Unit soft-deletes, so the FK never clears.
        $unitIds = Unit::whereIn('id', $memberships->pluck('unit_id')->filter()->unique())
            ->orderBy('number')
            ->pluck('id')
            ->all();
        $choosing = count($unitIds) > 1;
        $first = $memberships->first();

        // Links whose unit was removed are not asked about.
        $onboarding = $memberships->filter(fn (Membership $m) => $m->unit_id === null || in_array($m->unit_id, $unitIds, true));
        $step = OnboardingHandler::firstStep($onboarding);

        [$state, $data] = match (true) {
            $step !== null => [$step, ['memberships' => $onboarding->modelKeys(), 'units' => $unitIds]],
            $choosing => [BotState::UNIT_CHOICE, ['units' => $unitIds]],
            default => [BotState::MENU, []],
        };

        try {
            // A savepoint: the unique violation must not abort the outer transaction.
            return DB::transaction(function () use ($first, $phone, $unitIds, $choosing, $state, $data) {
                $conversation = BotConversation::create([
                    'condominium_id' => $first->condominium_id,
                    'user_id' => $first->user_id,
                    'unit_id' => $choosing ? null : ($unitIds[0] ?? null),
                    'phone' => $phone,
                    'state' => $state,
                    'data' => $data,
                ]);
                $conversation->touchActivity();
                $conversation->save();

                return $conversation;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->openConversation($first->condominium_id, $phone)
                ?? throw new \RuntimeException('Open conversation vanished.');
        }
    }

    /**
     * The answer to the first message, which is not read as an answer.
     *
     * @return list<string>
     */
    private function greeting(BotConversation $conversation, Input $input): array
    {
        // "PARAR" as the first message (the announcement came days ago).
        if ($this->optsOutOfAnnouncements($conversation, $input)) {
            return [AnnouncementConfirmation::OPTED_OUT];
        }

        $greeting = match ($conversation->state) {
            BotState::UNIT_CONFIRM, BotState::PRIVACY_NOTICE => OnboardingHandler::prompt($conversation),
            BotState::UNIT_CHOICE => UnitChoiceHandler::question($conversation->data['units']),
            default => Messages::menu($conversation),
        };

        return $input->isText() ? [$greeting] : [Messages::MEDIA_NOT_UNDERSTOOD, $greeting];
    }

    /** "PARAR" (#17): stops the announcements of the condominium, at any time. */
    private function optsOutOfAnnouncements(BotConversation $conversation, Input $input): bool
    {
        if (! $input->isText() || ! in_array(rtrim($input->normalized(), '!.?,;: '), self::ANNOUNCEMENT_OPT_OUT_COMMANDS, true)) {
            return false;
        }

        app(AnnouncementConfirmation::class)->optOut($conversation->condominium_id, $conversation->user_id);

        return true;
    }

    /**
     * Global commands, typed alone at any step (#34). Null when the message
     * is not one, and goes to the state's handler.
     */
    private function command(BotConversation $conversation, Input $input, BotContext $context): ?Transition
    {
        if (! $input->isText()) {
            return null;
        }

        $command = $input->normalized();

        // No task yet and no menu before these steps: ask again, not an
        // error. A greeting (a second "oi") is no answer either (#86).
        if (in_array($conversation->state, self::BEFORE_MENU, true)
            && (in_array($command, [...self::MENU_COMMANDS, ...self::BACK_COMMANDS, ...self::HANDOFF_COMMANDS], true)
                || $input->isGreeting())) {
            return $this->handlerFor($conversation->state)->back($conversation, $context);
        }

        // "cancelar" about a reservation in "Meus pedidos" (#28) is read by
        // the step itself: taken as "cancel the task", it would answer
        // "cancelei" while the reservation stays.
        if ($command === 'cancelar' && in_array($conversation->state, MyRequestsHandler::READS_CANCELAR, true)) {
            return null;
        }

        if ($this->optsOutOfAnnouncements($conversation, $input)) {
            return Transition::reply(AnnouncementConfirmation::OPTED_OUT);
        }

        if (in_array($command, self::MENU_COMMANDS, true)) {
            return $this->toMenu($conversation);
        }

        if (in_array($command, self::BACK_COMMANDS, true)) {
            return $this->handlerFor($conversation->state)->back($conversation, $context)
                ?? $this->toMenu($conversation);
        }

        if (in_array($command, self::HANDOFF_COMMANDS, true)) {
            return $this->toSyndic($conversation);
        }

        return null;
    }

    /**
     * Audio, stickers and files are not understood (#34): say so instead of
     * dropping them. A photo is welcome only at the occurrence photo step.
     * The rest of an album lands on the summary (#11): not an error.
     */
    private function media(BotConversation $conversation, Input $input): ?Transition
    {
        if ($input->isText() || $conversation->state === BotState::OCCURRENCE_PHOTO) {
            return null;
        }

        if ($input->type === 'image' && $conversation->state === BotState::OCCURRENCE_CONFIRM) {
            return Transition::reply(Messages::ONE_PHOTO_ONLY);
        }

        // The onboarding question again, so the resident knows what to answer (#44).
        if (in_array($conversation->state, [BotState::UNIT_CONFIRM, BotState::PRIVACY_NOTICE], true)) {
            return Transition::reply(Messages::MEDIA_NOT_UNDERSTOOD, OnboardingHandler::prompt($conversation))->invalid();
        }

        return Transition::reply(Messages::MEDIA_NOT_UNDERSTOOD)->invalid();
    }

    /**
     * Back to the menu. A task in progress is cancelled and the menu opens
     * a new conversation, so the next answer is read as an option.
     */
    private function toMenu(BotConversation $conversation): Transition
    {
        if ($conversation->flow === null) {
            return Transition::reply(Messages::menu($conversation))->to(BotState::MENU, []);
        }

        return Transition::reply(...Messages::leaving($conversation))->then(Messages::menu($conversation))
            ->end(ConversationOutcome::CANCELLED, continueIn: BotState::MENU);
    }

    /**
     * "Falar com o síndico" from anywhere (#12). A task in progress ends as
     * handed off, and the message to the syndic starts in a new
     * conversation; already writing one, the prompt is shown again.
     */
    private function toSyndic(BotConversation $conversation): Transition
    {
        // Only for a unit or a porter (#90): back to the menu, cancelling a task.
        if (! $conversation->unit_id && ! $conversation->isPorter()) {
            $transition = MenuHandler::syndicMessageResidentsOnly();

            return $conversation->flow === null
                ? $transition->to(BotState::MENU, [])
                : $transition->end(ConversationOutcome::CANCELLED, continueIn: BotState::MENU);
        }

        if ($conversation->flow === null) {
            return MenuHandler::syndicMessage($conversation);
        }

        if ($conversation->flow === BotFlow::HANDOFF) {
            return Transition::reply(SyndicMessageHandler::PROMPT)->to(BotState::SYNDIC_MESSAGE, []);
        }

        return Transition::reply(...Messages::leaving($conversation))->then(SyndicMessageHandler::PROMPT)
            ->end(ConversationOutcome::HANDOFF, continueIn: BotState::SYNDIC_MESSAGE, continueFlow: BotFlow::HANDOFF);
    }

    private function apply(BotConversation $conversation, Transition $transition): void
    {
        $conversation->touchActivity($transition->invalid);

        if ($transition->state) {
            $conversation->state = $transition->state;
        }
        if ($transition->data !== null) {
            $conversation->data = $transition->data;
        }
        if ($transition->flow) {
            $conversation->startFlow($transition->flow);
        }
        if ($transition->goalReached) {
            $conversation->goal_reached_at = CarbonImmutable::now();
        }
        if ($transition->unitId) {
            $conversation->unit_id = $transition->unitId;
        }

        if (! $transition->outcome) {
            $conversation->save();

            return;
        }

        $conversation->close($transition->outcome);

        if ($transition->continueIn) {
            BotConversation::create([
                'condominium_id' => $conversation->condominium_id,
                'user_id' => $conversation->user_id,
                'unit_id' => $conversation->unit_id,
                'phone' => $conversation->phone,
                'state' => $transition->continueIn,
                'flow' => $transition->continueFlow,
                'data' => $transition->continueData ?? [],
            ]);
        }
    }

    private function handlerFor(BotState $state): StateHandler
    {
        return app(match ($state) {
            BotState::MENU => MenuHandler::class,
            BotState::UNIT_CHOICE => UnitChoiceHandler::class,
            BotState::UNIT_CONFIRM, BotState::PRIVACY_NOTICE => OnboardingHandler::class,
            BotState::OCCURRENCE_CATEGORY, BotState::OCCURRENCE_DESCRIPTION, BotState::OCCURRENCE_PHOTO, BotState::OCCURRENCE_CONFIRM => OccurrenceHandler::class,
            BotState::RESERVATION_AREA, BotState::RESERVATION_DATE, BotState::RESERVATION_TIME, BotState::RESERVATION_CONFIRM => ReservationHandler::class,
            BotState::MY_REQUESTS, BotState::MY_REQUESTS_ITEM, BotState::MY_REQUESTS_INFO, BotState::MY_REQUESTS_CANCEL,
            BotState::PROTOCOL_QUERY => MyRequestsHandler::class,
            BotState::SYNDIC_MESSAGE, BotState::SYNDIC_CONFIRM => SyndicMessageHandler::class,
            BotState::ANYTHING_ELSE => AnythingElseHandler::class,
            BotState::RATING_RESOLVED, BotState::RATING_SCORE, BotState::RATING_COMMENT,
            BotState::RATING_REOPEN_REASON => RatingHandler::class,
            BotState::ANNOUNCEMENT => AnnouncementHandler::class,
        });
    }
}
