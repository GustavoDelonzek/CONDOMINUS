<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Bot\Messages;
use App\Bot\Transition;
use App\Models\BotConversation;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Support\LocalDate;
use App\Support\ProtocolNumber;
use App\Support\StatusLabel;

/**
 * Look up a protocol typed by the resident (#35). Only the resident's own
 * occurrences and reservations in this condominium are found: anyone
 * else's protocol answers "not found", exactly like one that does not
 * exist. A bare number ("42") searches both kinds.
 */
class ProtocolHandler implements StateHandler
{
    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return null;
    }

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $parsed = ProtocolNumber::parse($input->text);

        if (! $parsed) {
            return Transition::reply('Protocolo inválido. Use o formato OC-42 (ocorrência) ou RS-17 (reserva).')->invalid();
        }

        [$kind, $number] = $parsed;
        $own = fn ($query) => $query
            ->where('condominium_id', $conversation->condominium_id)
            ->where('user_id', $conversation->user_id)
            ->where('number', $number);

        $occurrence = $kind !== ProtocolNumber::RESERVATION ? $own(Occurrence::query())->first() : null;
        $reservation = $kind !== ProtocolNumber::OCCURRENCE ? $own(Reservation::query())->first() : null;

        $answers = [];
        if ($occurrence) {
            $msg = "*Ocorrência {$occurrence->protocol}*\nStatus: ".StatusLabel::occurrence($occurrence->status)."\nDescrição: {$occurrence->description}";
            if ($occurrence->admin_response) {
                $msg .= "\nResposta: {$occurrence->admin_response}";
            }
            $answers[] = $msg;
        }
        if ($reservation) {
            $answers[] = "*Reserva {$reservation->protocol}*\nStatus: ".StatusLabel::reservation($reservation->status)."\nData: "
                .LocalDate::format($reservation->start_time, $context->timezone());
        }

        $transition = Transition::reply($answers === [] ? 'Protocolo não encontrado.' : implode("\n\n", $answers), Messages::ANYTHING_ELSE)
            ->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);

        // Answered, but not what the resident was after (#48).
        return $answers === [] ? $transition->invalid() : $transition;
    }
}
