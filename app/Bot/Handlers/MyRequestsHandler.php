<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Bot\Messages;
use App\Bot\Options;
use App\Bot\Transition;
use App\Enums\OccurrenceEventType;
use App\Enums\OccurrenceStatus;
use App\Enums\ReservationStatus;
use App\Http\Services\OccurrenceService;
use App\Models\BotConversation;
use App\Models\CommonArea;
use App\Models\Occurrence;
use App\Models\OccurrenceEvent;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Reservations\BookingRuleViolation;
use App\Services\Reservations\ReservationLifecycleService;
use App\Support\LocalDate;
use App\Support\ProtocolNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * "Meus pedidos" (#28), in place of "Consultar protocolo": the resident's
 * latest occurrences and next reservations, numbered. Choosing one (by
 * its number, or typing its protocol, OC-42 / RS-17) shows it with what
 * can be done: add information to an occurrence not yet closed, or cancel
 * a reservation within the rules of its area (#42).
 *
 * Every lookup is by user_id + condominium_id of the conversation: anyone
 * else's request answers "not found", exactly like one that does not
 * exist. Of the timeline, only what the resident may see is read (#70).
 *
 * Data kept between steps: items (the numbered list, kind + id) and the
 * chosen request (kind, id).
 */
class MyRequestsHandler implements StateHandler
{
    public const MAX_OCCURRENCES = 5;

    public const MAX_RESERVATIONS = 5;

    /** Steps where "cancelar" is about the reservation, not the task (see BotEngine). */
    public const READS_CANCELAR = [BotState::MY_REQUESTS_ITEM, BotState::MY_REQUESTS_CANCEL];

    /** Last timeline entries shown with an occurrence. */
    private const TIMELINE_ENTRIES = 4;

    /** Characters of a text from the timeline repeated in a message. */
    private const EXCERPT = 150;

    /** Characters of the last answer in the list. */
    private const LIST_EXCERPT = 80;

    /** Longest text accepted by "Adicionar informação". */
    public const MAX_INFO_LENGTH = 1000;

    /** Not just "Encerrar": it could be read as closing the occurrence. */
    private const DONE = 'Encerrar consulta';

    private const OCCURRENCE_ACTIONS = ['Adicionar informação', 'Voltar para a lista', self::DONE];

    private const OCCURRENCE_ALIASES = [
        0 => ['adicionar', 'informacao', 'info'],
        1 => ['lista'],
    ];

    private const RESERVATION_ACTIONS = ['Cancelar reserva', 'Voltar para a lista', self::DONE];

    private const RESERVATION_ALIASES = [
        0 => ['cancelar'],
        1 => ['lista'],
    ];

    private const CANCEL_OPTIONS = ['Sim, cancelar a reserva', 'Não, manter a reserva'];

    private const CANCEL_ALIASES = [
        0 => ['sim', 's'],
        1 => ['nao', 'n', 'manter'],
    ];

    private const CHOOSE_HINT = 'Responda com o número de um pedido para ver o andamento, adicionar informação ou cancelar uma reserva. Também pode digitar um protocolo (ex.: OC-42 ou RS-17).';

    private const PORTER_CHOOSE_HINT = 'Responda com o número de uma ocorrência para ver o andamento ou adicionar informação. Também pode digitar o protocolo (ex.: OC-42).';

    public function __construct(
        private readonly OccurrenceService $occurrences,
        private readonly ReservationLifecycleService $lifecycle,
    ) {}

    /** From the menu: the list, starting the task. */
    public function open(BotConversation $conversation, BotContext $context): Transition
    {
        return $this->list($conversation, $context)->flow(BotFlow::MY_REQUESTS);
    }

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        return match ($conversation->state) {
            BotState::MY_REQUESTS_ITEM => $this->action($conversation, $input, $context),
            BotState::MY_REQUESTS_INFO => $this->addInfo($conversation, $input, $context),
            BotState::MY_REQUESTS_CANCEL => $this->confirmCancel($conversation, $input, $context),
            // MY_REQUESTS, and PROTOCOL_QUERY saved before #28.
            default => $this->choose($conversation, $input, $context),
        };
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return match ($conversation->state) {
            BotState::MY_REQUESTS_ITEM => $this->list($conversation, $context),
            BotState::MY_REQUESTS_INFO, BotState::MY_REQUESTS_CANCEL => $this->reopen($conversation, $context),
            default => null,
        };
    }

    /**
     * *Meus pedidos*
     *
     * *Ocorrências*
     * 1 - OC-3 · Vazamento: Água no teto
     *     Em andamento · Síndico: "O encanador vem amanhã."
     *
     * *Próximas reservas*
     * 2 - RS-2 · Salão de Festas
     *     Sáb 27/12 18:00–23:00 · Confirmada
     */
    private function list(BotConversation $conversation, BotContext $context, string $intro = ''): Transition
    {
        $occurrences = $this->own($conversation, Occurrence::query())
            ->orderByDesc('created_at')
            ->orderByDesc('number')
            ->limit(self::MAX_OCCURRENCES)
            ->get();

        // A porter does not book (#90): no reservations part.
        $porter = $conversation->isPorter();

        // Upcoming: not over yet, any status but blocks (which have no resident).
        // Pending and confirmed first: denied or canceled ones never push
        // an active reservation out of the list.
        $reservations = $porter ? collect() : $this->own($conversation, Reservation::query())
            ->where('status', '!=', ReservationStatus::BLOCKED->value)
            ->where('end_time', '>', now())
            ->orderByRaw('CASE WHEN status IN (?, ?) THEN 0 ELSE 1 END', [ReservationStatus::PENDING->value, ReservationStatus::CONFIRMED->value])
            ->orderBy('start_time')
            ->limit(self::MAX_RESERVATIONS)
            ->get();

        $items = [];
        $lines = [$intro.'*Meus pedidos*', '', '*Ocorrências*'];

        foreach ($occurrences as $occurrence) {
            $items[] = ['kind' => ProtocolNumber::OCCURRENCE, 'id' => $occurrence->id];
            $reply = $this->lastReply($occurrence);
            $lines[] = count($items)." - {$occurrence->protocol} · {$occurrence->title}";
            $lines[] = '     '.$occurrence->statusEnum()->label()
                .($reply !== null ? ' · Síndico: "'.Str::limit(Str::squish($reply), self::LIST_EXCERPT, '…').'"' : '');
        }
        if ($occurrences->isEmpty()) {
            $lines[] = 'Nenhuma ocorrência registrada.';
        }

        if (! $porter) {
            $lines[] = '';
            $lines[] = '*Próximas reservas*';

            foreach ($reservations as $reservation) {
                $items[] = ['kind' => ProtocolNumber::RESERVATION, 'id' => $reservation->id];
                $lines[] = count($items)." - {$reservation->protocol} · {$this->areaName($reservation)}";
                $lines[] = '     '.$this->period($reservation, $context, withYear: false).' · '.$reservation->statusEnum()->label();
            }
            if ($reservations->isEmpty()) {
                $lines[] = 'Nenhuma reserva futura.';
            }
        }

        $lines[] = '';
        $lines[] = match (true) {
            $porter && $items === [] => 'Para consultar uma ocorrência antiga, digite o protocolo (ex.: OC-42). Para voltar, digite *menu*.',
            $porter => self::PORTER_CHOOSE_HINT,
            $items === [] => 'Para consultar um pedido antigo, digite o protocolo (ex.: RS-17). Para voltar, digite *menu*.',
            default => self::CHOOSE_HINT,
        };

        return Transition::reply(implode("\n", $lines))->to(BotState::MY_REQUESTS, ['items' => $items]);
    }

    /**
     * A number of the list, or a protocol with its kind (OC-42, RS-17). A
     * bare number is always read as a position of the list.
     */
    private function choose(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $items = $conversation->data['items'] ?? [];
        $answer = $input->normalized();

        if (ctype_digit($answer) && isset($items[(int) $answer - 1])) {
            $item = $items[(int) $answer - 1];
            $request = $this->find($conversation, $item['kind'], fn (Builder $query) => $query->whereKey($item['id']));

            return $request
                ? $this->show($conversation, $request, $context)
                : $this->list($conversation, $context, "Esse pedido não está mais disponível.\n\n");
        }

        $parsed = ProtocolNumber::parse($input->text);

        if (! $parsed || $parsed[0] === null) {
            return Transition::reply(
                'Opção inválida. Responda com o número de um pedido da lista ou digite o protocolo completo (ex.: OC-42 ou RS-17).'
            )->invalid();
        }

        [$kind, $number] = $parsed;
        $request = $this->find($conversation, $kind, fn (Builder $query) => $query->where('number', $number));

        if (! $request) {
            // Answered, but not what the resident was after (#48).
            return Transition::reply('Protocolo não encontrado. Confira o número ou escolha um pedido da lista.')->invalid();
        }

        return $this->show($conversation, $request, $context);
    }

    /**
     * The request with what can be done with it. With nothing to do, the
     * task is over. Seeing the status is the goal of the task (#99): from
     * here on, leaving it is not giving up (see BotConversation::close).
     */
    private function show(BotConversation $conversation, Occurrence|Reservation $request, BotContext $context): Transition
    {
        $data = [
            'items' => $conversation->data['items'] ?? [],
            'kind' => $request instanceof Occurrence ? ProtocolNumber::OCCURRENCE : ProtocolNumber::RESERVATION,
            'id' => $request->id,
        ];

        if ($request instanceof Occurrence) {
            $text = $this->describeOccurrence($request, $context);
            $actions = $request->statusEnum() !== OccurrenceStatus::CLOSED ? self::OCCURRENCE_ACTIONS : null;
        } else {
            $text = $this->describeReservation($request, $context);
            $actions = null;

            try {
                $this->lifecycle->assertCancelableByResident($request, $this->resident($conversation));
                $actions = self::RESERVATION_ACTIONS;
            } catch (BookingRuleViolation $violation) {
                if ($violation->reason === BookingRuleViolation::CANCEL_TOO_LATE) {
                    $text .= "\n_{$violation->getMessage()}_";
                }
            }
        }

        if ($actions === null) {
            return Transition::reply($text, Messages::ANYTHING_ELSE)
                ->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);
        }

        return Transition::reply($text."\n\n".Options::render('O que deseja fazer?', $actions))
            ->to(BotState::MY_REQUESTS_ITEM, $data)
            ->goalReached();
    }

    /** The chosen request again, after "voltar". */
    private function reopen(BotConversation $conversation, BotContext $context): Transition
    {
        $request = $this->selected($conversation);

        return $request
            ? $this->show($conversation, $request, $context)
            : $this->list($conversation, $context);
    }

    private function action(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $request = $this->selected($conversation);

        if (! $request) {
            return $this->list($conversation, $context, "Esse pedido não está mais disponível.\n\n");
        }

        if ($request instanceof Occurrence) {
            // Here "cancelar" means what it means anywhere else: back to the menu.
            if ($input->normalized() === 'cancelar') {
                return Transition::reply(...Messages::leaving($conversation))->then(Messages::menu($conversation))
                    ->end(ConversationOutcome::CANCELLED, continueIn: BotState::MENU);
            }

            return match (Options::pick($input, self::OCCURRENCE_ACTIONS, self::OCCURRENCE_ALIASES)) {
                0 => $request->statusEnum() === OccurrenceStatus::CLOSED
                    ? $this->show($conversation, $request, $context)
                    : Transition::reply("*Adicionar informação – {$request->protocol}*\nEscreva o que quer acrescentar. Fica registrado na ocorrência e o síndico vê no painel.")
                        ->to(BotState::MY_REQUESTS_INFO, $conversation->data),
                1 => $this->list($conversation, $context),
                2 => $this->done(),
                default => Transition::reply('Responda *1* para adicionar informação, *2* para voltar à lista ou *3* para encerrar a consulta.')->invalid(),
            };
        }

        return match (Options::pick($input, self::RESERVATION_ACTIONS, self::RESERVATION_ALIASES)) {
            0 => Transition::reply(
                "Cancelar a reserva *{$request->protocol}* — {$this->areaName($request)}, {$this->period($request, $context)}?\n\n"
                .Options::render('Confirma o cancelamento?', self::CANCEL_OPTIONS),
            )->to(BotState::MY_REQUESTS_CANCEL, $conversation->data),
            1 => $this->list($conversation, $context),
            2 => $this->done(),
            default => Transition::reply('Responda *1* para cancelar a reserva, *2* para voltar à lista ou *3* para encerrar a consulta.')->invalid(),
        };
    }

    /**
     * Leaving, like "menu": the status shown before makes the task
     * completed, measured the same way however the resident leaves.
     */
    private function done(): Transition
    {
        return Transition::reply(Messages::ANYTHING_ELSE)
            ->end(ConversationOutcome::CANCELLED, continueIn: BotState::ANYTHING_ELSE);
    }

    /**
     * The text becomes a resident_info event in the timeline, and the
     * syndics are told like of a new occurrence (#51).
     */
    private function addInfo(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        if ($input->text === '') {
            return Transition::reply('Por favor, escreva sua resposta.')->invalid();
        }

        if (mb_strlen($input->text) > self::MAX_INFO_LENGTH) {
            return Transition::reply('Texto muito longo. Envie no máximo '.self::MAX_INFO_LENGTH.' caracteres.')->invalid();
        }

        $occurrence = $this->selected($conversation);

        if (! $occurrence instanceof Occurrence) {
            return $this->list($conversation, $context, "Esse pedido não está mais disponível.\n\n");
        }

        try {
            $this->occurrences->addResidentInfo($occurrence, $input->text);
        } catch (UnprocessableEntityHttpException) {
            return Transition::reply(
                "A ocorrência *{$occurrence->protocol}* foi encerrada e não recebe mais informações.",
                Messages::ANYTHING_ELSE,
            )->end(ConversationOutcome::REFUSED, continueIn: BotState::ANYTHING_ELSE);
        }

        $told = $this->occurrences->notifySyndics($occurrence, OccurrenceService::residentInfoText($occurrence, $input->text)) > 0
            ? 'O síndico será avisado.'
            : 'O síndico verá no painel.';

        return Transition::reply(
            "Informação adicionada à ocorrência *{$occurrence->protocol}*.\n{$told}\nStatus: {$occurrence->statusEnum()->label()}",
            Messages::ANYTHING_ELSE,
        )->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);
    }

    /**
     * The service checks again, under the row lock, what was checked when
     * the option was offered: the syndic may have decided in between.
     */
    private function confirmCancel(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $reservation = $this->selected($conversation);

        if (! $reservation instanceof Reservation) {
            return $this->list($conversation, $context, "Esse pedido não está mais disponível.\n\n");
        }

        // "cancelar" here could mean either answer: ask for the number.
        $choice = $input->normalized() === 'cancelar'
            ? null
            : Options::pick($input, self::CANCEL_OPTIONS, self::CANCEL_ALIASES);

        return match ($choice) {
            0 => $this->cancel($conversation, $reservation),
            1 => Transition::reply("Tudo bem, a reserva *{$reservation->protocol}* continua como está.", Messages::ANYTHING_ELSE)
                ->end(ConversationOutcome::CANCELLED, continueIn: BotState::ANYTHING_ELSE),
            default => Transition::reply('Responda *1* para cancelar a reserva ou *2* para mantê-la.')->invalid(),
        };
    }

    private function cancel(BotConversation $conversation, Reservation $reservation): Transition
    {
        try {
            // A savepoint inside the engine's transaction: a refusal does not abort it.
            $this->lifecycle->cancelByResident($reservation, $this->resident($conversation));
        } catch (BookingRuleViolation $violation) {
            return Transition::reply("Não foi possível cancelar: {$violation->getMessage()}", Messages::ANYTHING_ELSE)
                ->end(ConversationOutcome::REFUSED, continueIn: BotState::ANYTHING_ELSE);
        }

        return Transition::reply(
            "Reserva *{$reservation->protocol}* cancelada.\nStatus: {$reservation->statusEnum()->label()}",
            Messages::ANYTHING_ELSE,
        )->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);
    }

    /**
     * *Ocorrência OC-3* — Vazamento: Água no teto
     * Status: Em andamento
     * Andamento:
     * 19/12 10:00 – Registrada
     * 19/12 14:30 – Síndico: "O encanador vem amanhã."
     */
    private function describeOccurrence(Occurrence $occurrence, BotContext $context): string
    {
        $lines = [
            "*Ocorrência {$occurrence->protocol}*".($occurrence->title ? " — {$occurrence->title}" : ''),
            'Status: '.$occurrence->statusEnum()->label(),
        ];

        // Only what the resident may see (#70); the latest entries, oldest first.
        $events = $occurrence->events()->visibleToResident()
            ->reorder()->orderByDesc('created_at')->orderByDesc('seq')
            ->limit(self::TIMELINE_ENTRIES)
            ->get()
            ->reverse();

        if ($events->isNotEmpty()) {
            $lines[] = 'Andamento:';
            foreach ($events as $event) {
                $lines[] = LocalDate::format($event->created_at, $context->timezone(), 'd/m H:i').' – '.$this->describeEvent($event);
            }
        }

        return implode("\n", $lines);
    }

    private function describeEvent(OccurrenceEvent $event): string
    {
        $text = fn () => '"'.Str::limit(Str::squish((string) $event->body), self::EXCERPT, '…').'"';

        return match ($event->type) {
            OccurrenceEventType::CREATED => 'Registrada',
            OccurrenceEventType::STATUS_CHANGED => 'Status: '.OccurrenceStatus::from($event->payload['to'])->label()
                .(($event->payload['reopened'] ?? false) ? ' (reaberta)' : ''),
            OccurrenceEventType::PUBLIC_REPLY => 'Síndico: '.$text(),
            OccurrenceEventType::RESIDENT_INFO => 'Você: '.$text(),
            OccurrenceEventType::ATTACHMENT_ADDED => 'Foto anexada',
            // Never reached: the query reads only what the resident may see.
            default => '',
        };
    }

    /**
     * *Reserva RS-2* — Salão de Festas
     * Data: Sáb 27/12/2026, 18:00–23:00
     * Status: Confirmada
     *
     * A denied or canceled one shows the reason, when there is one.
     */
    private function describeReservation(Reservation $reservation, BotContext $context): string
    {
        $status = $reservation->statusEnum();
        $lines = [
            "*Reserva {$reservation->protocol}* — {$this->areaName($reservation)}",
            'Data: '.$this->period($reservation, $context),
            'Status: '.$status->label(),
        ];

        $reason = match ($status) {
            ReservationStatus::DENIED => $reservation->decision_reason,
            ReservationStatus::CANCELED => $reservation->cancel_reason,
            default => null,
        };

        if ($reason !== null && trim($reason) !== '') {
            $lines[] = 'Motivo: "'.Str::limit(Str::squish($reason), self::EXCERPT, '…').'"';
        }

        return implode("\n", $lines);
    }

    /** The last public reply, read through what the resident may see (#70). */
    private function lastReply(Occurrence $occurrence): ?string
    {
        return OccurrenceEvent::query()
            ->visibleToResident()
            ->where('occurrence_id', $occurrence->id)
            ->where('type', OccurrenceEventType::PUBLIC_REPLY)
            ->orderByDesc('created_at')
            ->orderByDesc('seq')
            ->value('body');
    }

    /** "Sáb 27/12/2026, 18:00–23:00"; an end on another day shows it. */
    private function period(Reservation $reservation, BotContext $context, bool $withYear = true): string
    {
        $start = CarbonImmutable::instance($reservation->start_time)->setTimezone($context->timezone());
        $end = CarbonImmutable::instance($reservation->end_time)->setTimezone($context->timezone());

        $day = ReservationHandler::dayLabel($start, $withYear);
        $until = $start->isSameDay($end) ? $end->format('H:i') : ReservationHandler::dayLabel($end, $withYear).' '.$end->format('H:i');

        return $withYear ? "{$day}, {$start->format('H:i')}–{$until}" : "{$day} {$start->format('H:i')}–{$until}";
    }

    private function areaName(Reservation $reservation): string
    {
        return CommonArea::withTrashed()->whereKey($reservation->common_area_id)->value('name') ?? '—';
    }

    /** The request chosen in this conversation, still the resident's. */
    private function selected(BotConversation $conversation): Occurrence|Reservation|null
    {
        $data = $conversation->data;

        if (! isset($data['kind'], $data['id'])) {
            return null;
        }

        return $this->find($conversation, $data['kind'], fn (Builder $query) => $query->whereKey($data['id']));
    }

    /**
     * One of the resident's own requests here, of $kind (OC or RS).
     *
     * @param  callable(Builder): mixed  $which
     */
    private function find(BotConversation $conversation, string $kind, callable $which): Occurrence|Reservation|null
    {
        // A porter does not book (#90): an RS protocol is not found, like the list hides them.
        if ($kind !== ProtocolNumber::OCCURRENCE && $conversation->isPorter()) {
            return null;
        }

        $query = $kind === ProtocolNumber::OCCURRENCE
            ? $this->own($conversation, Occurrence::query())
            : $this->own($conversation, Reservation::query())->where('status', '!=', ReservationStatus::BLOCKED->value);

        $which($query);

        /** @var Occurrence|Reservation|null */
        return $query->first();
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function own(BotConversation $conversation, Builder $query): Builder
    {
        return $query
            ->where('condominium_id', $conversation->condominium_id)
            ->where('user_id', $conversation->user_id);
    }

    private function resident(BotConversation $conversation): User
    {
        return User::findOrFail($conversation->user_id);
    }
}
