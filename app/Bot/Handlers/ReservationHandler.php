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
use App\Models\Reservation;
use App\Support\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Area, date, start time, then the reservation is checked against the
 * area's rules and registered. Dates and hours are read in the
 * condominium's time zone (#37).
 */
class ReservationHandler implements StateHandler
{
    public const DATE_PROMPT = "Qual dia você quer reservar? (Exemplo: 25/12, 'hoje' ou 'amanhã'):";

    public const TIME_PROMPT = 'Qual o horário de início? (Exemplo: 14:00):';

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        return match ($conversation->state) {
            BotState::RESERVATION_AREA => $this->area($conversation, $input),
            BotState::RESERVATION_DATE => $this->date($conversation, $input, $context),
            default => $this->time($conversation, $input, $context),
        };
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return match ($conversation->state) {
            BotState::RESERVATION_DATE => Transition::reply(MenuHandler::areaList($conversation->data['available_areas'] ?? []))
                ->to(BotState::RESERVATION_AREA),
            BotState::RESERVATION_TIME => Transition::reply(self::DATE_PROMPT)->to(BotState::RESERVATION_DATE),
            default => null,
        };
    }

    private function area(BotConversation $conversation, Input $input): Transition
    {
        $data = $conversation->data;
        $areaIds = $data['available_areas'] ?? [];
        $names = CommonArea::whereIn('id', $areaIds)->pluck('name', 'id');
        $index = Options::pick($input, array_map(fn ($id) => $names[$id] ?? '', $areaIds));

        if ($index === null) {
            return Transition::reply('Opção inválida. Responda com o número da área na lista.')->invalid();
        }

        return Transition::reply(self::DATE_PROMPT)
            ->to(BotState::RESERVATION_DATE, [...$data, 'common_area_id' => $data['available_areas'][$index]]);
    }

    private function date(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $date = LocalDate::parseDate($input->text, $context->timezone());

        if (! $date) {
            return Transition::reply("Data inválida. Use DD/MM/AAAA (exemplo: 25/12/2026), 'hoje' ou 'amanhã'.")->invalid();
        }

        if (LocalDate::isBeforeToday($date)) {
            return Transition::reply('Essa data já passou. Informe hoje ou uma data futura.')->invalid();
        }

        return Transition::reply(self::TIME_PROMPT)
            ->to(BotState::RESERVATION_TIME, [...$conversation->data, 'date' => $date->format('Y-m-d')]);
    }

    private function time(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $time = LocalDate::parseTime($input->text);
        if (! $time) {
            return Transition::reply('Horário inválido. Exemplo: 19:00')->invalid();
        }

        try {
            // A savepoint: a failed insert must not abort the transaction
            // the engine saves the conversation in.
            return DB::transaction(fn () => $this->book($conversation, $time, $context));
        } catch (DeadlockException $e) {
            // Not rolled back to the savepoint: the whole transaction is
            // aborted, so the engine cannot go on with it.
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return Transition::reply('Não consegui registrar a reserva. Tente novamente.');
        }
    }

    private function book(BotConversation $conversation, string $time, BotContext $context): Transition
    {
        $data = $conversation->data;
        $backToDate = fn (string $message) => Transition::reply($message)->to(BotState::RESERVATION_DATE, $data)->invalid();

        // Everything below runs in the condominium's zone (#37): the
        // instant, opening hours and the month of the monthly limit.
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], $context->timezone());
        $startTime = LocalDate::at($day, $time);
        $commonArea = CommonArea::findOrFail($data['common_area_id']);
        $rules = $commonArea->booking_rules ?? [];

        $maxDurationHours = data_get($rules, 'max_duration_hours') ?: 4;
        $endTime = $startTime->addHours($maxDurationHours);

        if ($startTime->isPast()) {
            return Transition::reply('Esse horário já passou. Escolha outro horário.')->invalid();
        }

        $minAdvanceHours = data_get($rules, 'min_advance_hours');
        $hoursUntilStart = ($startTime->timestamp - now()->timestamp) / 3600;
        if ($minAdvanceHours && $hoursUntilStart < $minAdvanceHours) {
            return $backToDate("Essa reserva precisa ser feita com pelo menos {$minAdvanceHours}h de antecedência. Escolha outra data ou horário.");
        }

        $opensAt = data_get($rules, 'opens_at');
        $closesAt = data_get($rules, 'closes_at');
        if ($opensAt && $closesAt) {
            $dayOpen = LocalDate::at($day, $opensAt);
            $dayClose = LocalDate::at($day, $closesAt);
            if ($dayClose->gt($dayOpen) && ($startTime->lt($dayOpen) || $endTime->gt($dayClose))) {
                return $backToDate("Esse espaço funciona das {$opensAt} às {$closesAt}. Escolha um horário dentro desse intervalo.");
            }
        }

        $maxPerMonth = data_get($rules, 'max_reservations_per_unit_per_month');
        if ($maxPerMonth) {
            $countThisMonth = Reservation::where('unit_id', $conversation->unit_id)
                ->where('common_area_id', $commonArea->id)
                ->whereIn('status', ['pending', 'confirmed', 'completed'])
                ->whereBetween('start_time', [$startTime->startOfMonth(), $startTime->endOfMonth()])
                ->count();
            if ($countThisMonth >= $maxPerMonth) {
                return Transition::reply(
                    "Você já atingiu o limite de {$maxPerMonth} reserva(s) por mês para esta unidade neste espaço.",
                    Messages::ANYTHING_ELSE,
                )->end(ConversationOutcome::REFUSED, continueIn: BotState::ANYTHING_ELSE);
            }
        }

        $taken = Reservation::where('common_area_id', $commonArea->id)
            ->where('status', 'confirmed')
            ->where(function ($q) use ($startTime, $endTime) {
                $q->whereBetween('start_time', [$startTime, $endTime])
                    ->orWhereBetween('end_time', [$startTime, $endTime]);
            })->exists();

        if ($taken) {
            return $backToDate('Desculpe, esse horário já está ocupado. Tente outra data ou horário.');
        }

        $requiresApproval = data_get($rules, 'requires_approval', false);

        $reservation = Reservation::create([
            'condominium_id' => $conversation->condominium_id,
            'user_id' => $conversation->user_id,
            'unit_id' => $conversation->unit_id,
            'common_area_id' => $commonArea->id,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'status' => $requiresApproval ? 'pending' : 'confirmed',
        ]);

        $message = $requiresApproval
            ? "Reserva solicitada! Aguardando aprovação do síndico.\n*Protocolo:* {$reservation->protocol}\n*Espaço:* {$commonArea->name}"
            : "Reserva confirmada!\n*Protocolo:* {$reservation->protocol}\n*Espaço:* {$commonArea->name}";

        return Transition::reply($message, Messages::ANYTHING_ELSE)
            ->end(ConversationOutcome::COMPLETED, continueIn: BotState::ANYTHING_ELSE);
    }
}
