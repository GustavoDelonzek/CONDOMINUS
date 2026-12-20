<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Bot\Messages;
use App\Bot\Options;
use App\Bot\Transition;
use App\Enums\OccurrenceCategory;
use App\Http\Services\OccurrenceService;
use App\Models\BotConversation;
use App\Models\Occurrence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Falar com o síndico" (#12), the honest version: no live chat. The
 * resident writes the message, confirms it, and it becomes an occurrence of
 * category Atendimento, with a protocol, that the syndic is told of (#51)
 * and answers from the panel. A live handoff is future work (#25).
 */
class SyndicMessageHandler implements StateHandler
{
    public const PROMPT = "*Falar com o síndico*\nEscreva sua mensagem para o síndico. Ela será registrada com um protocolo e respondida por aqui.";

    /** Characters of the message repeated in the summary; data keeps it whole. */
    private const SUMMARY_EXCERPT = 500;

    private const CONFIRM_OPTIONS = ['Enviar', 'Cancelar'];

    private const CONFIRM_ALIASES = [
        0 => ['sim', 's', 'ok', 'confirmar', 'confirmo', 'pode enviar'],
        1 => ['nao', 'n'],
    ];

    public function __construct(private readonly OccurrenceService $occurrences) {}

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        if ($input->text === '') {
            return Transition::reply('Por favor, escreva sua resposta.')->invalid();
        }

        return match ($conversation->state) {
            BotState::SYNDIC_MESSAGE => $this->confirmation(['message' => $input->text]),
            default => $this->confirm($conversation, $input, $conversation->data),
        };
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return $conversation->state === BotState::SYNDIC_CONFIRM
            ? Transition::reply(self::PROMPT)->to(BotState::SYNDIC_MESSAGE, [])
            : null;
    }

    private function confirmation(array $data): Transition
    {
        $message = Str::limit($data['message'], self::SUMMARY_EXCERPT, '…');

        return Transition::reply(
            "*Confira sua mensagem ao síndico:*\n{$message}\n\n"
            .Options::render('Posso enviar?', self::CONFIRM_OPTIONS)
            ."\n\n_Para corrigir a mensagem, digite *voltar*._",
        )->to(BotState::SYNDIC_CONFIRM, $data);
    }

    private function confirm(BotConversation $conversation, Input $input, array $data): Transition
    {
        return match (Options::pick($input, self::CONFIRM_OPTIONS, self::CONFIRM_ALIASES)) {
            0 => $this->register($conversation, $data),
            1 => Transition::reply(Messages::CANCELLED, Messages::menu($conversation))
                ->end(ConversationOutcome::CANCELLED, continueIn: BotState::MENU),
            default => Transition::reply('Responda *1* para enviar ou *2* para cancelar.')->invalid(),
        };
    }

    /**
     * The syndic's message leaves once the engine's transaction commits.
     */
    private function register(BotConversation $conversation, array $data): Transition
    {
        // Only a conversation saved without the message (none today) lacks it.
        if (! isset($data['message'])) {
            return Transition::reply(self::PROMPT)->to(BotState::SYNDIC_MESSAGE, []);
        }

        // Without a unit, only a porter writes (#90): the porter link may
        // have been deactivated mid-task while another link stays.
        if ($conversation->unit_id === null && ! $conversation->isPorter()) {
            return MenuHandler::syndicMessageResidentsOnly()
                ->end(ConversationOutcome::CANCELLED, continueIn: BotState::MENU);
        }

        // One transaction: the occurrence and its "created" event (#39).
        $occurrence = DB::transaction(fn () => Occurrence::create([
            'condominium_id' => $conversation->condominium_id,
            'user_id' => $conversation->user_id,
            'unit_id' => $conversation->unit_id,
            'category' => OccurrenceCategory::SERVICE,
            'channel' => 'whatsapp',
            'description' => $data['message'],
            'status' => 'open',
        ]));

        // Honest about who will be told: the notice is only queued, and
        // without a syndic to message the request still waits in the panel.
        $told = $this->occurrences->notifySyndics($occurrence) > 0
            ? 'O síndico será avisado e responderá por aqui.'
            : 'O síndico verá seu pedido no painel e responderá por aqui.';

        return Transition::reply(
            "Registramos seu pedido *{$occurrence->protocol}*.\n{$told}\n"
            ."Status: {$occurrence->statusEnum()->label()}",
            Messages::ANYTHING_ELSE,
        )->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);
    }
}
