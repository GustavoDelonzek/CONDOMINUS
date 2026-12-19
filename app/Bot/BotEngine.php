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
use Illuminate\Database\UniqueConstraintViolationException;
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
                $conversation = $this->start($membership, $phone);
                if ($conversation->wasRecentlyCreated) {
                    return [Messages::MENU];
                }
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
     * Open a conversation at the menu, counting the first message. If
     * another worker opened one in the meantime (only when the cache lock
     * was lost), return that one instead, for the message to be handled
     * in it.
     */
    private function start(Membership $membership, string $phone): BotConversation
    {
        try {
            // A savepoint: the unique violation must not abort the outer transaction.
            return DB::transaction(function () use ($membership, $phone) {
                $conversation = BotConversation::create([
                    'condominium_id' => $membership->condominium_id,
                    'user_id' => $membership->user_id,
                    'unit_id' => $membership->unit_id,
                    'phone' => $phone,
                    'state' => BotState::MENU,
                ]);
                $conversation->touchActivity();
                $conversation->save();

                return $conversation;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->openConversation($membership->condominium_id, $phone)
                ?? throw new \RuntimeException('Open conversation vanished.');
        }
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
