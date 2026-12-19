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
 * Category, description, then a summary to confirm before the occurrence
 * is registered (#40). The title is derived from the category and the
 * description, and the priority comes from the category (see Occurrence).
 *
 * The photo step (OCCURRENCE_PHOTO) is ready for #11 but out of the flow
 * until photos are stored: asking for one to throw it away would mislead
 * the resident.
 */
class OccurrenceHandler implements StateHandler
{
    public const DESCRIPTION_PROMPT = 'Agora, descreva o que aconteceu em detalhes:';

    /** Characters of the description repeated in the summary; data keeps it whole. */
    private const SUMMARY_EXCERPT = 500;

    private const CONFIRM_OPTIONS = ['Confirmar', 'Cancelar'];

    private const CONFIRM_ALIASES = [
        0 => ['sim', 's', 'ok', 'confirmo', 'pode registrar'],
        1 => ['nao', 'n'],
    ];

    public function __construct(private readonly OccurrenceService $occurrences) {}

    public static function categoryPrompt(): string
    {
        return Options::render(
            "*Nova Ocorrência*\nQual é o assunto? Responda com o número:",
            self::categoryLabels(),
        );
    }

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $data = $conversation->data;

        if ($input->text === '' && $conversation->state !== BotState::OCCURRENCE_PHOTO) {
            return Transition::reply('Por favor, escreva sua resposta.')->invalid();
        }

        return match ($conversation->state) {
            BotState::OCCURRENCE_CATEGORY => $this->category($input, $data),
            BotState::OCCURRENCE_DESCRIPTION => $this->confirmation([...$data, 'description' => $input->text]),
            BotState::OCCURRENCE_PHOTO => $this->photo($input, $data),
            default => $this->confirm($conversation, $input, $data),
        };
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return match ($conversation->state) {
            BotState::OCCURRENCE_DESCRIPTION => Transition::reply(self::categoryPrompt())->to(BotState::OCCURRENCE_CATEGORY),
            BotState::OCCURRENCE_PHOTO, BotState::OCCURRENCE_CONFIRM => Transition::reply(self::DESCRIPTION_PROMPT)
                ->to(BotState::OCCURRENCE_DESCRIPTION),
            default => null,
        };
    }

    private function category(Input $input, array $data): Transition
    {
        $index = Options::pick($input, self::categoryLabels());

        if ($index === null) {
            $count = count(OccurrenceCategory::forResidents());

            return Transition::reply("Opção inválida. Responda com o número de 1 a {$count}.", self::categoryPrompt())->invalid();
        }

        $category = OccurrenceCategory::forResidents()[$index];

        return Transition::reply("*{$category->label()}*\n".self::DESCRIPTION_PROMPT)
            ->to(BotState::OCCURRENCE_DESCRIPTION, [...$data, 'category' => $category->value]);
    }

    /**
     * The photo step, for #11: a photo, or any text such as "pular", moves
     * on to the summary. The photo is not stored yet.
     */
    private function photo(Input $input, array $data): Transition
    {
        if (! $input->isText() && $input->type !== 'image') {
            return Transition::reply("Aqui só consigo receber uma foto. Envie a foto ou digite 'pular'.")->invalid();
        }

        return $this->confirmation($data);
    }

    /**
     * The summary of what will be registered, with the choice to confirm.
     */
    private function confirmation(array $data): Transition
    {
        $category = OccurrenceCategory::tryFrom($data['category'] ?? '');

        // Only a conversation saved by an older flow lacks the category.
        if ($category === null) {
            return Transition::reply(self::categoryPrompt())->to(BotState::OCCURRENCE_CATEGORY, $data);
        }

        $description = Str::limit($data['description'], self::SUMMARY_EXCERPT, '…');

        return Transition::reply(
            "*Confira sua ocorrência:*\nAssunto: {$category->label()}\nDescrição: {$description}\n\n"
            .Options::render('Está tudo certo?', self::CONFIRM_OPTIONS)
            ."\n\n_Para corrigir a descrição, digite *voltar*._",
        )->to(BotState::OCCURRENCE_CONFIRM, $data);
    }

    private function confirm(BotConversation $conversation, Input $input, array $data): Transition
    {
        return match (Options::pick($input, self::CONFIRM_OPTIONS, self::CONFIRM_ALIASES)) {
            0 => $this->register($conversation, $data),
            1 => Transition::reply(Messages::CANCELLED, Messages::MENU)
                ->end(ConversationOutcome::CANCELLED, continueIn: BotState::MENU),
            default => Transition::reply('Responda *1* para confirmar ou *2* para cancelar.')->invalid(),
        };
    }

    private function register(BotConversation $conversation, array $data): Transition
    {
        // One transaction: the occurrence and its "created" event (#39).
        $occurrence = DB::transaction(fn () => Occurrence::create([
            'condominium_id' => $conversation->condominium_id,
            'user_id' => $conversation->user_id,
            'unit_id' => $conversation->unit_id,
            'category' => OccurrenceCategory::from($data['category']),
            'channel' => 'whatsapp',
            'description' => $data['description'],
            'status' => 'open',
        ]));

        // Sent once the engine's transaction commits (#51).
        $this->occurrences->notifySyndics($occurrence);

        return Transition::reply(
            "Ocorrência registrada com sucesso!\n*Protocolo:* {$occurrence->protocol}\n"
            ."Assunto: {$occurrence->category->label()}\nStatus: {$occurrence->statusEnum()->label()}\n\n"
            .'Aguarde o retorno da administração.',
            Messages::ANYTHING_ELSE,
        )->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);
    }

    /** @return list<string> */
    private static function categoryLabels(): array
    {
        return array_map(fn (OccurrenceCategory $category) => $category->label(), OccurrenceCategory::forResidents());
    }
}
