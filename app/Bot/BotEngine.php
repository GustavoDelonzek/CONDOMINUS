<?php

namespace App\Bot;

use App\Bot\Handlers\AnythingElseHandler;
use App\Bot\Handlers\MenuHandler;
use App\Bot\Handlers\OccurrenceHandler;
use App\Bot\Handlers\ProtocolHandler;
use App\Bot\Handlers\ReservationHandler;
use App\Bot\Handlers\StateHandler;
use App\Models\BotConversation;
use App\Models\Membership;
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
    private const CANCEL = ['0', 'cancelar', 'sair'];

    /**
     * @return list<string>
     */
    public function handle(Membership $membership, string $phone, Input $input): array
    {
        return DB::transaction(function () use ($membership, $phone, $input) {
            $context = new BotContext($membership->condominium_id);
            $conversation = $this->openConversation($membership->condominium_id, $phone);

            if (in_array($input->normalized(), self::CANCEL, true)) {
                if ($conversation) {
                    $conversation->touchActivity();
                    $conversation->close(ConversationOutcome::CANCELLED);
                }

                return [Messages::MENU];
            }

            if (! $conversation) {
                $conversation = $this->start($membership, $phone, BotState::MENU);
                $conversation->touchActivity();
                $conversation->save();

                return [Messages::MENU];
            }

            $transition = $this->handlerFor($conversation->state)->handle($conversation, $input, $context);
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
        $conversation = BotConversation::open()
            ->where('condominium_id', $condominiumId)
            ->where('phone', $phone)
            ->first();

        if ($conversation?->isExpired()) {
            $conversation->close(ConversationOutcome::ABANDONED);

            return null;
        }

        return $conversation;
    }

    private function start(Membership $membership, string $phone, BotState $state): BotConversation
    {
        return BotConversation::create([
            'condominium_id' => $membership->condominium_id,
            'user_id' => $membership->user_id,
            'unit_id' => $membership->unit_id,
            'phone' => $phone,
            'state' => $state,
        ]);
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
            $conversation->flow = $transition->flow;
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
            ]);
        }
    }

    private function handlerFor(BotState $state): StateHandler
    {
        return app(match ($state) {
            BotState::MENU, BotState::UNIT_CHOICE => MenuHandler::class,
            BotState::OCCURRENCE_TITLE, BotState::OCCURRENCE_DESCRIPTION, BotState::OCCURRENCE_PHOTO => OccurrenceHandler::class,
            BotState::RESERVATION_AREA, BotState::RESERVATION_DATE, BotState::RESERVATION_TIME => ReservationHandler::class,
            BotState::PROTOCOL_QUERY => ProtocolHandler::class,
            BotState::ANYTHING_ELSE => AnythingElseHandler::class,
        });
    }
}
