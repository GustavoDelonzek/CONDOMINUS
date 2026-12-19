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

/**
 * Title, description, optional photo, then the occurrence is registered.
 * The photo itself is not stored yet (#11).
 */
class OccurrenceHandler implements StateHandler
{
    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $data = $conversation->data;

        return match ($conversation->state) {
            BotState::OCCURRENCE_TITLE => Transition::reply('Agora, descreva o que aconteceu em detalhes:')
                ->to(BotState::OCCURRENCE_DESCRIPTION, [...$data, 'title' => $input->text]),
            BotState::OCCURRENCE_DESCRIPTION => Transition::reply("Se quiser, envie uma foto (ou digite 'pular'):")
                ->to(BotState::OCCURRENCE_PHOTO, [...$data, 'description' => $input->text]),
            default => $this->register($conversation, $data),
        };
    }

    private function register(BotConversation $conversation, array $data): Transition
    {
        $occurrence = Occurrence::create([
            'condominium_id' => $conversation->condominium_id,
            'user_id' => $conversation->user_id,
            'unit_id' => $conversation->unit_id,
            'category' => 'WhatsApp',
            'channel' => 'whatsapp',
            'description' => "[{$data['title']}] {$data['description']}",
            'status' => 'open',
        ]);

        return Transition::reply(
            "Ocorrência registrada com sucesso!\n*Protocolo:* {$occurrence->protocol}\n\nAguarde o retorno da administração.",
            Messages::ANYTHING_ELSE,
        )->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);
    }
}
