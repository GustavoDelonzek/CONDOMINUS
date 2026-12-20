<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Bot\Messages;
use App\Bot\Options;
use App\Bot\Transition;
use App\Models\BotConversation;
use App\Models\CommonArea;
use App\Services\Reservations\BookingRuleViolation;
use App\Services\Reservations\ReservationBookingService;
use App\Services\Reservations\ReservationNotifier;
use App\Services\Reservations\Slot;
use App\Support\LocalDate;
use App\Support\StatusLabel;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use InvalidArgumentException;
use Throwable;

/**
 * Area, then one of the next free dates, then one of its free periods,
 * then a summary to confirm (#41). The resident never types an hour: the
 * bot offers what ReservationBookingService finds free, and the period
 * gives start and end. A day with a single free period skips that step.
 *
 * Data kept between steps: common_area_id, dates (offered, Y-m-d), date,
 * slots (offered periods of the date) and slot (the chosen one).
 */
class ReservationHandler implements StateHandler
{
    /** Dates offered at once: within the 10 rows of a WhatsApp list (#30). */
    public const MAX_DATES = 8;

    private const WEEKDAYS = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

    private const CONFIRM_OPTIONS = ['Confirmar', 'Cancelar'];

    private const CONFIRM_ALIASES = [
        0 => ['sim', 's', 'ok', 'confirmo'],
        1 => ['nao', 'n'],
    ];

    public function __construct(
        private readonly ReservationBookingService $booking,
        private readonly ReservationNotifier $notifier,
    ) {}

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $data = $conversation->data;

        return match ($conversation->state) {
            BotState::RESERVATION_AREA => $this->area($input, $data, $context),
            BotState::RESERVATION_DATE => $this->date($input, $data, $context),
            BotState::RESERVATION_TIME => $this->period($input, $data, $context),
            default => $this->confirm($conversation, $input, $data, $context),
        };
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        $data = $conversation->data;

        return match ($conversation->state) {
            BotState::RESERVATION_DATE => Transition::reply(MenuHandler::areaList($data['available_areas'] ?? []))
                ->to(BotState::RESERVATION_AREA),
            BotState::RESERVATION_TIME => $this->offerDates($data, $context),
            BotState::RESERVATION_CONFIRM => count($data['slots'] ?? []) > 1
                ? $this->offerPeriods($data, $context)
                : $this->offerDates($data, $context),
            default => null,
        };
    }

    private function area(Input $input, array $data, BotContext $context): Transition
    {
        $areaIds = $data['available_areas'] ?? [];
        $names = CommonArea::whereIn('id', $areaIds)->pluck('name', 'id');
        $index = Options::pick($input, array_map(fn ($id) => $names[$id] ?? '', $areaIds));

        if ($index === null) {
            return Transition::reply('Opção inválida. Responda com o número da área na lista.')->invalid();
        }

        return $this->offerDates([...$data, 'common_area_id' => $areaIds[$index]], $context);
    }

    /**
     * The next dates with a free period, numbered. With none, the resident
     * stays at the area list to pick another.
     */
    private function offerDates(array $data, BotContext $context, string $intro = ''): Transition
    {
        unset($data['dates'], $data['date'], $data['slots'], $data['slot']);
        $area = $this->areaOf($data);

        if (! $area) {
            return Transition::reply(MenuHandler::areaList($data['available_areas'] ?? []))->to(BotState::RESERVATION_AREA, $data);
        }

        $rules = $this->booking->rules($area);
        $today = CarbonImmutable::now($context->timezone());
        $free = array_slice(
            $this->booking->availability($area, $today->format('Y-m-d'), $today->addDays($rules->maxAdvanceDays)->format('Y-m-d')),
            0, self::MAX_DATES, preserve_keys: true,
        );

        if ($free === []) {
            return Transition::reply(
                $intro."Não há datas livres para *{$area->name}* nos próximos {$rules->maxAdvanceDays} dias.",
                MenuHandler::areaList($data['available_areas'] ?? []),
            )->to(BotState::RESERVATION_AREA, $data);
        }

        $labels = [];
        foreach ($free as $date => $slots) {
            $labels[] = $this->dayLabel($slots[0]->start).' ('.implode(', ', array_map(fn (Slot $slot) => $slot->label, $slots)).')';
        }

        return Transition::reply(
            $intro.Options::render("*{$area->name}* – datas livres:", $labels)
            ."\n\nResponda com o número da data. Também pode digitar uma data (ex.: 15/01).",
        )->to(BotState::RESERVATION_DATE, [...$data, 'dates' => array_keys($free)]);
    }

    private function date(Input $input, array $data, BotContext $context): Transition
    {
        // A conversation saved by the old flow (typed date and hour) has no offered dates.
        if (! isset($data['dates'])) {
            return $this->offerDates($data, $context);
        }

        // By number only: the offered dates are kept as Y-m-d, not as labels.
        $answer = $input->normalized();
        if (ctype_digit($answer) && isset($data['dates'][(int) $answer - 1])) {
            return $this->chooseDate($data, $data['dates'][(int) $answer - 1], $context);
        }

        $typed = LocalDate::parseDate($input->text, $context->timezone());
        if (! $typed) {
            return Transition::reply('Opção inválida. Responda com o número de uma data da lista.')->invalid();
        }

        return $this->chooseDate($data, $typed->format('Y-m-d'), $context);
    }

    /**
     * The free periods of the chosen date: straight to the summary when
     * there is only one.
     */
    private function chooseDate(array $data, string $date, BotContext $context): Transition
    {
        $area = $this->areaOf($data);
        if (! $area) {
            // Deactivated mid-conversation: back to the area list.
            return $this->offerDates($data, $context);
        }

        $slots = $this->booking->availability($area, $date, $date)[$date] ?? [];

        if ($slots === []) {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $context->timezone());

            return Transition::reply("Não há período livre em {$day->format('d/m/Y')}. Escolha uma das datas da lista.")->invalid();
        }

        $data = [...$data, 'date' => $date, 'slots' => array_map(fn (Slot $slot) => $slot->toArray(), $slots)];

        return count($slots) === 1
            ? $this->summary([...$data, 'slot' => 0], $context)
            : $this->offerPeriods($data, $context);
    }

    private function offerPeriods(array $data, BotContext $context): Transition
    {
        unset($data['slot']);
        $slots = $this->slots($data, $context);
        $day = $this->dayLabel($slots[0]->start);

        return Transition::reply(
            Options::render("Períodos livres em {$day}:", array_map(fn (Slot $slot) => $slot->describe(), $slots))
            ."\n\nResponda com o número do período.",
        )->to(BotState::RESERVATION_TIME, $data);
    }

    private function period(Input $input, array $data, BotContext $context): Transition
    {
        if (! isset($data['slots'])) {
            return $this->offerDates($data, $context);
        }

        $index = Options::pick($input, array_map(fn (Slot $slot) => $slot->label, $this->slots($data, $context)));

        if ($index === null) {
            return Transition::reply('Opção inválida. Responda com o número do período na lista.')->invalid();
        }

        return $this->summary([...$data, 'slot' => $index], $context);
    }

    private function summary(array $data, BotContext $context): Transition
    {
        $area = $this->areaOf($data);
        $slot = $this->slots($data, $context)[$data['slot']];
        $approval = $area && $this->booking->rules($area)->requiresApproval
            ? "\n_A reserva precisa da aprovação do síndico._"
            : '';

        return Transition::reply(
            "*Confira sua reserva:*\nEspaço: ".($area->name ?? '—')."\nData: {$this->dayLabel($slot->start, withYear: true)}\nPeríodo: {$slot->describe()}{$approval}\n\n"
            .Options::render('Está tudo certo?', self::CONFIRM_OPTIONS)
            ."\n\n_Para escolher outra data ou período, digite *voltar*._",
        )->to(BotState::RESERVATION_CONFIRM, $data);
    }

    private function confirm(BotConversation $conversation, Input $input, array $data, BotContext $context): Transition
    {
        return match (Options::pick($input, self::CONFIRM_OPTIONS, self::CONFIRM_ALIASES)) {
            0 => $this->register($conversation, $data, $context),
            1 => Transition::reply(Messages::CANCELLED, Messages::MENU)
                ->end(ConversationOutcome::CANCELLED, continueIn: BotState::MENU),
            default => Transition::reply('Responda *1* para confirmar ou *2* para cancelar.')->invalid(),
        };
    }

    private function register(BotConversation $conversation, array $data, BotContext $context): Transition
    {
        $area = $this->areaOf($data);
        $slot = $this->slots($data, $context)[$data['slot'] ?? 0] ?? null;

        if (! $area || ! $slot) {
            return $this->offerDates($data, $context);
        }

        try {
            // The service's transaction is a savepoint inside the engine's:
            // a refused or failed booking does not abort it.
            $reservation = $this->booking->book($area, $conversation->unit_id, $conversation->user_id, $slot->start, $slot->end);
        } catch (BookingRuleViolation $violation) {
            return $this->refused($violation, $data, $context);
        } catch (InvalidArgumentException $e) {
            // Not transient (unit outside the area's condominium): retrying would loop.
            report($e);

            return Transition::reply('Não consegui registrar a reserva. Fale com o síndico.', Messages::ANYTHING_ELSE)
                ->end(ConversationOutcome::ERROR, continueIn: BotState::ANYTHING_ELSE);
        } catch (DeadlockException $e) {
            // Not rolled back to the savepoint: the whole transaction is
            // aborted, so the engine cannot go on with it.
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return Transition::reply('Não consegui registrar a reserva. Tente novamente.');
        }

        if ($reservation->status === 'pending') {
            // Sent once the engine's transaction commits (#84).
            $this->notifier->pendingToSyndics($reservation);
        }

        $status = StatusLabel::reservation($reservation->status);
        $title = $reservation->status === 'pending' ? 'Reserva solicitada!' : 'Reserva confirmada!';
        $next = $reservation->status === 'pending' ? "\n\nAguarde a aprovação do síndico." : '';

        return Transition::reply(
            "{$title}\n*Protocolo:* {$reservation->protocol}\nEspaço: {$area->name}\n"
            ."Data: {$this->dayLabel($slot->start, withYear: true)}\nPeríodo: {$slot->describe()}\nStatus: {$status}{$next}",
            Messages::ANYTHING_ELSE,
        )->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);
    }

    /**
     * The booking was refused at the last moment. The monthly limit ends
     * the task; a period taken or no longer in the window in the meantime
     * gets the free dates again.
     */
    private function refused(BookingRuleViolation $violation, array $data, BotContext $context): Transition
    {
        return match ($violation->reason) {
            BookingRuleViolation::MONTHLY_LIMIT => Transition::reply(
                "Não foi possível reservar: {$violation->getMessage()}",
                Messages::ANYTHING_ELSE,
            )->end(ConversationOutcome::REFUSED, continueIn: BotState::ANYTHING_ELSE),
            BookingRuleViolation::AREA_INACTIVE => Transition::reply(
                'Esse espaço não está mais disponível para reservas.',
                Messages::ANYTHING_ELSE,
            )->end(ConversationOutcome::REFUSED, continueIn: BotState::ANYTHING_ELSE),
            default => $this->offerDates($data, $context, "Esse período acabou de ficar indisponível.\n\n")->invalid(),
        };
    }

    private function areaOf(array $data): ?CommonArea
    {
        return isset($data['common_area_id'])
            ? CommonArea::where('is_active', true)->find($data['common_area_id'])
            : null;
    }

    /** @return list<Slot> the offered periods of the chosen date */
    private function slots(array $data, BotContext $context): array
    {
        return array_map(fn (array $slot) => new Slot(
            $slot['label'],
            CarbonImmutable::parse($slot['start_time'])->setTimezone($context->timezone()),
            CarbonImmutable::parse($slot['end_time'])->setTimezone($context->timezone()),
        ), $data['slots'] ?? []);
    }

    /** "Sáb 26/12", or "Sáb 26/12/2026". */
    public static function dayLabel(CarbonImmutable $day, bool $withYear = false): string
    {
        return self::WEEKDAYS[$day->dayOfWeek].' '.$day->format($withYear ? 'd/m/Y' : 'd/m');
    }
}
