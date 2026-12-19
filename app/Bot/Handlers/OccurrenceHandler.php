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
use Illuminate\Support\Facades\DB;

/**
 * Title, description, optional photo, then the occurrence is registered.
 * The photo itself is not stored yet (#11): it only moves the flow on.
 */
class OccurrenceHandler implements StateHandler
{
    public const TITLE_PROMPT = "*Nova Ocorrência*\nDigite um título curto para o seu registro:";

    public const DESCRIPTION_PROMPT = 'Agora, descreva o que aconteceu em detalhes:';

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $data = $conversation->data;

        if ($input->text === '' && $conversation->state !== BotState::OCCURRENCE_PHOTO) {
            return Transition::reply('Por favor, escreva sua resposta.')->invalid();
        }

        return match ($conversation->state) {
            BotState::OCCURRENCE_TITLE => Transition::reply(self::DESCRIPTION_PROMPT)
                ->to(BotState::OCCURRENCE_DESCRIPTION, [...$data, 'title' => $input->text]),
            BotState::OCCURRENCE_DESCRIPTION => Transition::reply("Se quiser, envie uma foto (ou digite 'pular'):")
                ->to(BotState::OCCURRENCE_PHOTO, [...$data, 'description' => $input->text]),
            default => $this->photo($conversation, $input, $data),
        };
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return match ($conversation->state) {
            BotState::OCCURRENCE_DESCRIPTION => Transition::reply(self::TITLE_PROMPT)->to(BotState::OCCURRENCE_TITLE),
            BotState::OCCURRENCE_PHOTO => Transition::reply(self::DESCRIPTION_PROMPT)->to(BotState::OCCURRENCE_DESCRIPTION),
            default => null,
        };
    }

    /**
     * A photo, or "pular", registers the occurrence. Any other text is a
     * reply the resident meant for this step: also accepted, as before.
     * Other media get a hint and the question again.
     */
    private function photo(BotConversation $conversation, Input $input, array $data): Transition
    {
        if (! $input->isText() && $input->type !== 'image') {
            return Transition::reply("Aqui só consigo receber uma foto. Envie a foto ou digite 'pular'.")->invalid();
        }

        return $this->register($conversation, $data);
    }

    private function register(BotConversation $conversation, array $data): Transition
    {
        // One transaction: the occurrence and its "created" event (#39).
        $occurrence = DB::transaction(fn () => Occurrence::create([
            'condominium_id' => $conversation->condominium_id,
            'user_id' => $conversation->user_id,
            'unit_id' => $conversation->unit_id,
            'category' => 'WhatsApp',
            'channel' => 'whatsapp',
            'description' => "[{$data['title']}] {$data['description']}",
            'status' => 'open',
        ]));

        return Transition::reply(
            "Ocorrência registrada com sucesso!\n*Protocolo:* {$occurrence->protocol}\n\nAguarde o retorno da administração.",
            Messages::ANYTHING_ELSE,
        )->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);
    }
}
