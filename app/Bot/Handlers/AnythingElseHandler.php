<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Bot\Messages;
use App\Bot\Transition;
use App\Models\BotConversation;

/**
 * "Posso te ajudar com mais alguma coisa?" after a task.
 */
class AnythingElseHandler implements StateHandler
{
    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $answer = $input->normalized();

        if (in_array($answer, ['sim', 's', 'yes'], true)) {
            return Transition::reply(Messages::menu($conversation))->to(BotState::MENU);
        }

        if (in_array($answer, ['nao', 'n', 'no'], true)) {
            return Transition::reply('Tudo certo! Fico à disposição. Até mais 👋')
                ->end(ConversationOutcome::CANCELLED);
        }

        return Transition::reply("Não entendi. Responda com 'sim' ou 'não'.")->invalid();
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return null;
    }
}
