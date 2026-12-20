<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Bot\Options;
use App\Bot\Transition;
use App\Enums\OccurrenceStatus;
use App\Http\Services\OccurrenceService;
use App\Models\BotConversation;
use App\Models\Occurrence;
use App\Services\Occurrences\OccurrenceRating;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Rating of the service after the syndic resolved an occurrence (#29); see
 * OccurrenceRating, which opens RATING_RESOLVED once the question is sent.
 *
 * RATING_RESOLVED and RATING_SCORE take only their answers: anything else
 * (a menu option, "oi", a number out of range, a command, a photo) lets
 * go of the conversation, and the message is handled as the first of a
 * new one. The score is saved as soon as it is given; the comment, asked
 * only for a low score, and the reason of a reopening come after, in a
 * conversation of their own, and are optional ("pular"); a greeting, a
 * bare number or a very short text there also lets go. Once the syndic
 * reopened the occurrence, the question lets go of every message.
 *
 * Data: occurrence_id. The occurrence is looked up among the resident's
 * own in the condominium.
 */
class RatingHandler implements StateHandler
{
    private const RESOLVED_OPTIONS = ['Sim', 'Não'];

    private const RESOLVED_ALIASES = [
        0 => ['s', 'resolvido', 'foi resolvido'],
        1 => ['nao', 'n', 'nao foi resolvido', 'nao resolvido'],
    ];

    private const SCORE_QUESTION = 'Que bom! De *1* a *5*, como você avalia o atendimento? (1 = muito ruim, 5 = muito bom)';

    /** Scores up to this one ask for a comment. */
    public const COMMENT_UP_TO = 3;

    private const COMMENT_PROMPT = 'Quer contar o que poderia ter sido melhor? Escreva aqui ou responda *pular*.';

    private const SKIP_WORDS = ['pular', 'nao', 'n', 'nada'];

    public const MAX_TEXT_LENGTH = 1000;

    /** Not a comment nor a reason: the resident is starting over. */
    private const GREETINGS = ['oi', 'ola', 'oie', 'bom dia', 'boa tarde', 'boa noite'];

    /** Shorter texts are not taken as a comment or a reason. */
    private const MIN_TEXT_LENGTH = 3;

    public function __construct(
        private readonly OccurrenceRating $rating,
        private readonly OccurrenceService $occurrences,
    ) {}

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $occurrence = $this->occurrence($conversation);
        $answerable = $occurrence && $input->isText() && $this->stillResolved($occurrence);

        return match ($conversation->state) {
            BotState::RATING_RESOLVED => $answerable ? $this->resolved($conversation, $occurrence, $input) : Transition::letGo(),
            BotState::RATING_SCORE => $answerable ? $this->score($conversation, $occurrence, $input) : Transition::letGo(),
            BotState::RATING_COMMENT => $this->comment($occurrence, $input),
            default => $this->reopenReason($occurrence, $input),
        };
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return null;
    }

    private function resolved(BotConversation $conversation, Occurrence $occurrence, Input $input): Transition
    {
        // "Sim!" or "Não." is still the answer: trailing punctuation is dropped.
        return match (Options::pick(self::withoutTrailingPunctuation($input), self::RESOLVED_OPTIONS, self::RESOLVED_ALIASES)) {
            0 => $this->confirmed($conversation, $occurrence),
            1 => $this->notResolved($conversation, $occurrence),
            default => Transition::letGo(),
        };
    }

    private function confirmed(BotConversation $conversation, Occurrence $occurrence): Transition
    {
        $this->rating->confirmResolved($occurrence);

        return Transition::reply(self::SCORE_QUESTION)
            ->to(BotState::RATING_SCORE, $conversation->data)
            ->flow(BotFlow::RATING);
    }

    /**
     * "Não": back to in_progress, and the syndics are told. Closed in the
     * meantime, it stays closed: a new occurrence is the way.
     */
    private function notResolved(BotConversation $conversation, Occurrence $occurrence): Transition
    {
        $reopened = $this->occurrences->reopenByResident($occurrence);
        $data = ['occurrence_id' => $occurrence->id];

        if ($occurrence->statusEnum() === OccurrenceStatus::CLOSED) {
            return Transition::reply(
                "A ocorrência *{$occurrence->protocol}* já foi encerrada pelo síndico. Se o problema continua, registre uma nova ocorrência pelo menu (digite *menu*)."
            )->flow(BotFlow::RATING)->end(ConversationOutcome::REFUSED);
        }

        $told = 'O síndico verá no painel.';
        if ($reopened) {
            $told = $this->occurrences->notifySyndics($occurrence, OccurrenceService::reopenedByResidentText($occurrence)) > 0
                ? 'O síndico será avisado.'
                : 'O síndico verá no painel.';
        }

        return Transition::reply(
            "Entendi. A ocorrência *{$occurrence->protocol}* voltou para *{$occurrence->statusEnum()->label()}*. {$told}\n"
            .'Se quiser, conte o que ainda falta resolver. Escreva aqui ou responda *pular*.'
        )->flow(BotFlow::RATING)
            ->end(ConversationOutcome::COMPLETED, continueIn: BotState::RATING_REOPEN_REASON, continueData: $data);
    }

    private function score(BotConversation $conversation, Occurrence $occurrence, Input $input): Transition
    {
        $answer = self::withoutTrailingPunctuation($input)->normalized();

        if (! ctype_digit($answer) || (int) $answer < 1 || (int) $answer > 5) {
            return Transition::letGo();
        }

        $score = (int) $answer;
        $this->rating->rate($occurrence, $score);

        if ($score > self::COMMENT_UP_TO) {
            return Transition::reply('Obrigado pela avaliação!')->end(ConversationOutcome::COMPLETED);
        }

        return Transition::reply("Obrigado pela avaliação!\n".self::COMMENT_PROMPT)
            ->end(ConversationOutcome::COMPLETED, continueIn: BotState::RATING_COMMENT, continueData: $conversation->data);
    }

    private function comment(?Occurrence $occurrence, Input $input): Transition
    {
        if ($invalid = $this->invalidText($input)) {
            return $invalid;
        }

        if ($this->skips($input)) {
            return Transition::reply('Tudo bem. Obrigado!')->end(ConversationOutcome::COMPLETED);
        }

        if ($this->startsOver($input)) {
            return Transition::letGo();
        }

        if ($occurrence) {
            $this->rating->comment($occurrence, $input->text);
        }

        return Transition::reply('Obrigado! Seu comentário foi registrado.')->end(ConversationOutcome::COMPLETED);
    }

    /** What is still missing: added to the occurrence like "Adicionar informação" (#28). */
    private function reopenReason(?Occurrence $occurrence, Input $input): Transition
    {
        if ($invalid = $this->invalidText($input)) {
            return $invalid;
        }

        if ($this->skips($input) || ! $occurrence) {
            return Transition::reply('Tudo bem. O síndico vai retomar o atendimento.')->end(ConversationOutcome::COMPLETED);
        }

        if ($this->startsOver($input)) {
            return Transition::letGo();
        }

        try {
            $this->occurrences->addResidentInfo($occurrence, $input->text);
        } catch (UnprocessableEntityHttpException) {
            return Transition::reply("A ocorrência *{$occurrence->protocol}* foi encerrada e não recebe mais informações.")
                ->end(ConversationOutcome::REFUSED);
        }

        $told = $this->occurrences->notifySyndics($occurrence, OccurrenceService::residentInfoText($occurrence, $input->text)) > 0
            ? 'O síndico será avisado.'
            : 'O síndico verá no painel.';

        return Transition::reply("Obrigado! Acrescentei à ocorrência *{$occurrence->protocol}*. {$told}")
            ->end(ConversationOutcome::COMPLETED);
    }

    private function invalidText(Input $input): ?Transition
    {
        if ($input->text === '') {
            return Transition::reply('Por favor, escreva sua resposta ou responda *pular*.')->invalid();
        }

        if (mb_strlen($input->text) > self::MAX_TEXT_LENGTH) {
            return Transition::reply('Texto muito longo. Envie no máximo '.self::MAX_TEXT_LENGTH.' caracteres.')->invalid();
        }

        return null;
    }

    /**
     * A greeting, a bare number (a menu option) or a text too short to
     * say anything is not a comment nor a reason: it goes on as usual.
     */
    private function startsOver(Input $input): bool
    {
        $text = $input->normalized();

        return ctype_digit($text)
            || mb_strlen($text) < self::MIN_TEXT_LENGTH
            || in_array(rtrim($text, '!.? '), self::GREETINGS, true)
            || $input->isGreeting();
    }

    /** The answer without the punctuation that may follow it ("Sim!", "5."). */
    private static function withoutTrailingPunctuation(Input $input): Input
    {
        return new Input(rtrim($input->text, '!.?,;: '), $input->type, $input->messageId);
    }

    /**
     * Reopened by the syndic in the meantime: the question no longer
     * applies. Closed after being resolved, it still does.
     */
    private function stillResolved(Occurrence $occurrence): bool
    {
        return in_array($occurrence->statusEnum(), [OccurrenceStatus::RESOLVED, OccurrenceStatus::CLOSED], true);
    }

    private function skips(Input $input): bool
    {
        return in_array($input->normalized(), self::SKIP_WORDS, true);
    }

    /** The resident's own occurrence of the conversation, if still there. */
    private function occurrence(BotConversation $conversation): ?Occurrence
    {
        $id = $conversation->data['occurrence_id'] ?? null;

        return $id === null ? null : Occurrence::query()
            ->where('condominium_id', $conversation->condominium_id)
            ->where('user_id', $conversation->user_id)
            ->whereKey($id)
            ->first();
    }
}
