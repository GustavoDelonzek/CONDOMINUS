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
use App\Jobs\StoreOccurrenceMedia;
use App\Models\BotConversation;
use App\Models\Occurrence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Category, description, an optional photo (#11), then a summary to
 * confirm before the occurrence is registered (#40). The title is derived
 * from the category and the description, and the priority comes from the
 * category (see Occurrence).
 *
 * The photo is only referenced here, by its WhatsApp message id: once the
 * occurrence exists, StoreOccurrenceMedia downloads, checks and stores it.
 */
class OccurrenceHandler implements StateHandler
{
    public const DESCRIPTION_PROMPT = 'Agora, descreva o que aconteceu em detalhes:';

    public const PHOTO_PROMPT = "Se quiser, envie *uma foto* do problema.\nSe não tiver foto, digite *pular*.";

    /** Answers that go on without a photo, compared without accents. */
    private const SKIP_PHOTO = ['pular', 'pula', 'nao', 'n', 'sem foto', 'nao tenho'];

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
            BotState::OCCURRENCE_DESCRIPTION => Transition::reply(self::PHOTO_PROMPT)
                ->to(BotState::OCCURRENCE_PHOTO, [...$data, 'description' => $input->text]),
            BotState::OCCURRENCE_PHOTO => $this->photo($conversation, $input, $data),
            default => $this->confirm($conversation, $input, $data),
        };
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return match ($conversation->state) {
            BotState::OCCURRENCE_DESCRIPTION => Transition::reply(self::categoryPrompt())->to(BotState::OCCURRENCE_CATEGORY),
            BotState::OCCURRENCE_PHOTO => Transition::reply(self::DESCRIPTION_PROMPT)->to(BotState::OCCURRENCE_DESCRIPTION),
            BotState::OCCURRENCE_CONFIRM => Transition::reply(self::PHOTO_PROMPT)->to(BotState::OCCURRENCE_PHOTO),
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
     * One photo, or "pular" (#11). A new photo replaces the one sent
     * before (after "voltar"); "pular" drops it. Its caption, if any,
     * goes with it to the timeline.
     */
    private function photo(BotConversation $conversation, Input $input, array $data): Transition
    {
        unset($data['photo']);

        if ($input->type === 'image') {
            // Without the id the photo cannot be downloaded.
            if (! $input->messageId) {
                return Transition::reply('Não consegui receber a foto. Envie de novo ou digite *pular*.')->invalid();
            }

            return $this->confirmation($conversation, [
                ...$data,
                'photo' => ['message_id' => $input->messageId, 'caption' => $input->text],
            ]);
        }

        if (! $input->isText()) {
            return Transition::reply("Aqui só consigo receber uma foto. Envie a foto ou digite 'pular'.")->invalid();
        }

        if (in_array($input->normalized(), self::SKIP_PHOTO, true)) {
            return $this->confirmation($conversation, $data);
        }

        return Transition::reply('Envie uma foto do problema ou digite *pular* para seguir sem foto.')->invalid();
    }

    /**
     * The summary of what will be registered, with the choice to confirm.
     * A porter's has no unit: it says where it comes from (#90).
     */
    private function confirmation(BotConversation $conversation, array $data): Transition
    {
        $category = OccurrenceCategory::tryFrom($data['category'] ?? '');

        // Only a conversation saved by an older flow lacks the category.
        if ($category === null) {
            return Transition::reply(self::categoryPrompt())->to(BotState::OCCURRENCE_CATEGORY, $data);
        }

        $description = Str::limit($data['description'], self::SUMMARY_EXCERPT, '…');
        $photo = isset($data['photo']) ? 'Foto: 1 anexada' : 'Foto: não enviada';
        $location = $conversation->isPorter() ? 'Local: '.Occurrence::NO_UNIT_LOCATION."\n" : '';

        return Transition::reply(
            "*Confira sua ocorrência:*\n{$location}Assunto: {$category->label()}\nDescrição: {$description}\n{$photo}\n\n"
            .Options::render('Está tudo certo?', self::CONFIRM_OPTIONS)
            ."\n\n_Para trocar a foto ou corrigir a descrição, digite *voltar*._",
        )->to(BotState::OCCURRENCE_CONFIRM, $data);
    }

    private function confirm(BotConversation $conversation, Input $input, array $data): Transition
    {
        return match (Options::pick($input, self::CONFIRM_OPTIONS, self::CONFIRM_ALIASES)) {
            0 => $this->register($conversation, $data),
            1 => Transition::reply(Messages::CANCELLED, Messages::menu($conversation))
                ->end(ConversationOutcome::CANCELLED, continueIn: BotState::MENU),
            default => Transition::reply('Responda *1* para confirmar ou *2* para cancelar.')->invalid(),
        };
    }

    private function register(BotConversation $conversation, array $data): Transition
    {
        // Without a unit, only a porter registers one (#90): the porter link
        // may have been deactivated mid-task while another link stays.
        if ($conversation->unit_id === null && ! $conversation->isPorter()) {
            return MenuHandler::residentsOnly('ocorrências')
                ->end(ConversationOutcome::CANCELLED, continueIn: BotState::MENU);
        }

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

        // Downloaded after the commit too, so the job finds the occurrence.
        if ($messageId = data_get($data, 'photo.message_id')) {
            StoreOccurrenceMedia::dispatch($occurrence->id, $messageId, data_get($data, 'photo.caption'))
                ->onQueue('default')
                ->afterCommit();
        }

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
