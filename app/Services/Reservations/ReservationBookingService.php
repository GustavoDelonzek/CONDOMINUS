<?php

namespace App\Services\Reservations;

use App\Enums\ReservationStatus;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Reservation;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The single way to book a common area (#41, #31), used by the bot and by
 * the panel: the periods of an area, which of them are free, and the
 * booking itself under the area's rules. Days and hours are in the
 * condominium's time zone (#37).
 */
class ReservationBookingService
{
    /**
     * Statuses that hold a period of the area: ReservationStatus::holding(),
     * the statuses of the exclusion constraint reservations_no_overlap (#10).
     */
    public const ACTIVE_STATUSES = ['pending', 'confirmed', 'blocked'];

    /** Postgres: a row conflicts with another under an exclusion constraint. */
    private const EXCLUSION_VIOLATION = '23P01';

    /** Statuses that count toward the monthly limit of a unit. */
    private const COUNTED_STATUSES = ['pending', 'confirmed', 'completed'];

    public function rules(CommonArea $area): BookingRules
    {
        return BookingRules::from($area->booking_rules);
    }

    public function timezone(CommonArea $area): string
    {
        return Condominium::whereKey($area->condominium_id)->value('timezone') ?? 'America/Sao_Paulo';
    }

    /**
     * Every period of the area on a local day ("Y-m-d"), free or not.
     *
     * @return list<Slot>
     */
    public function slotsOn(CommonArea $area, string $day): array
    {
        return $this->slotsFor($this->rules($area), CarbonImmutable::createFromFormat('!Y-m-d', $day, $this->timezone($area)));
    }

    /**
     * The free periods of the area from $from to $to (local days "Y-m-d",
     * both inclusive), for a reservation made now: inside the advance
     * window and not overlapping a pending or confirmed reservation or a
     * block of the area. The
     * monthly limit depends on the unit and is checked when booking.
     *
     * @return array<string, list<Slot>> by day, only days with a free period, in order
     */
    public function availability(CommonArea $area, string $from, string $to): array
    {
        if (! $area->is_active) {
            return [];
        }

        $timezone = $this->timezone($area);
        $rules = $this->rules($area);
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone);
        $last = CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone);

        $slots = [];
        for ($day = $first; $day->lte($last); $day = $day->addDay()) {
            foreach ($this->slotsFor($rules, $day) as $slot) {
                if ($this->timingViolation($rules, $slot) === null) {
                    $slots[] = $slot;
                }
            }
        }

        if ($slots === []) {
            return [];
        }

        // Slots are ordered by start: the last one may not end latest.
        $latestEnd = collect($slots)->max(fn (Slot $slot) => $slot->end);

        $taken = Reservation::query()
            ->where('common_area_id', $area->id)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->where('start_time', '<', $latestEnd)
            ->where('end_time', '>', $slots[0]->start)
            ->get(['start_time', 'end_time']);

        $free = [];
        foreach ($slots as $slot) {
            if (! $this->overlapsAny($slot, $taken)) {
                $free[$slot->start->format('Y-m-d')][] = $slot;
            }
        }

        return $free;
    }

    /**
     * Book one period of the area for a unit. Start and end must be those
     * of one of the area's periods. A booking confirmed by the syndic
     * ($confirmedBy) is confirmed; otherwise it waits for approval when
     * the area requires it.
     *
     * Two guards against double booking (#10). The transaction locks the
     * area, so two bookings of the same area take turns between the checks
     * and the insert: this is what keeps the monthly limit, which the
     * database cannot express, from being passed by two requests at once.
     * Under it, the exclusion constraint reservations_no_overlap refuses an
     * overlapping row whatever wrote it; that refusal comes back as
     * SLOT_TAKEN, like the check.
     *
     * @throws BookingRuleViolation
     */
    public function book(
        CommonArea $area,
        string $unitId,
        string $userId,
        DateTimeInterface $start,
        DateTimeInterface $end,
        ?string $confirmedBy = null,
        ?string $notes = null,
    ): Reservation {
        return $this->guardingOverlaps(fn () => DB::transaction(function () use ($area, $unitId, $userId, $start, $end, $confirmedBy, $notes) {
            $area = CommonArea::whereKey($area->id)->lockForUpdate()->first();

            if (! $area?->is_active) {
                throw new BookingRuleViolation(BookingRuleViolation::AREA_INACTIVE, 'Esse espaço não está disponível para reservas.');
            }

            if (! Unit::whereKey($unitId)->where('condominium_id', $area->condominium_id)->exists()) {
                throw new InvalidArgumentException('The unit is not in the condominium of the area.');
            }

            $timezone = $this->timezone($area);
            $rules = $this->rules($area);
            $start = CarbonImmutable::instance($start)->setTimezone($timezone);
            $end = CarbonImmutable::instance($end)->setTimezone($timezone);

            $slot = collect($this->slotsFor($rules, $start->startOfDay()))
                ->first(fn (Slot $slot) => $slot->start->equalTo($start) && $slot->end->equalTo($end))
                ?? throw new BookingRuleViolation(BookingRuleViolation::INVALID_SLOT, 'Início e fim não correspondem a um período desse espaço.');

            if ($violation = $this->timingViolation($rules, $slot)) {
                throw $violation;
            }

            if ($this->holdersOf($area, $slot->start, $slot->end)->exists()) {
                throw $this->slotTaken();
            }

            if ($rules->maxPerUnitPerMonth !== null) {
                $month = $slot->start->startOfMonth();
                $count = Reservation::query()
                    ->where('unit_id', $unitId)
                    ->where('common_area_id', $area->id)
                    ->whereIn('status', self::COUNTED_STATUSES)
                    ->where('start_time', '>=', $month)
                    ->where('start_time', '<', $month->addMonth())
                    ->count();

                if ($count >= $rules->maxPerUnitPerMonth) {
                    throw new BookingRuleViolation(
                        BookingRuleViolation::MONTHLY_LIMIT,
                        "Essa unidade já atingiu o limite de {$rules->maxPerUnitPerMonth} reserva(s) por mês neste espaço.",
                    );
                }
            }

            $confirmed = $confirmedBy !== null || ! $rules->requiresApproval;

            return Reservation::create([
                'condominium_id' => $area->condominium_id,
                'common_area_id' => $area->id,
                'unit_id' => $unitId,
                'user_id' => $userId,
                'start_time' => $slot->start,
                'end_time' => $slot->end,
                'status' => ($confirmed ? ReservationStatus::CONFIRMED : ReservationStatus::PENDING)->value,
                'notes' => $notes,
                'decided_at' => $confirmedBy !== null ? now() : null,
                'decided_by' => $confirmedBy,
            ]);
        }));
    }

    /**
     * The syndic blocks the area from $start to $end (#42), for
     * maintenance or an event of the condominium: a reservation with
     * status blocked and no unit or resident, which takes the period like
     * any other and comes out of the availability. Free times, not bound to
     * the area's periods. Refused when a pending or confirmed reservation
     * overlaps it: the syndic decides about those first.
     *
     * @throws BookingRuleViolation
     */
    public function block(CommonArea $area, DateTimeInterface $start, DateTimeInterface $end, string $syndicId, ?string $reason = null): Reservation
    {
        if ($end <= $start) {
            throw new InvalidArgumentException('The block must end after it starts.');
        }

        return $this->guardingOverlaps(fn () => DB::transaction(function () use ($area, $start, $end, $syndicId, $reason) {
            $area = CommonArea::whereKey($area->id)->lockForUpdate()->firstOrFail();

            $holders = $this->holdersOf($area, $start, $end)->orderBy('start_time')->get();

            if ($holders->isNotEmpty()) {
                $blocked = $holders->every(fn (Reservation $reservation) => $reservation->status === ReservationStatus::BLOCKED->value);

                throw new BookingRuleViolation(BookingRuleViolation::SLOT_TAKEN, $blocked
                    ? 'O espaço já está bloqueado nesse período.'
                    : 'Há reservas nesse período ('.$holders->pluck('protocol')->filter()->implode(', ').'). Recuse ou cancele antes de bloquear.');
            }

            return Reservation::create([
                'condominium_id' => $area->condominium_id,
                'common_area_id' => $area->id,
                'unit_id' => null,
                'user_id' => null,
                'start_time' => $start,
                'end_time' => $end,
                'status' => ReservationStatus::BLOCKED->value,
                'decided_at' => now(),
                'decided_by' => $syndicId,
                'decision_reason' => $reason,
            ]);
        }));
    }

    /** Reservations of the area that hold part of [$start, $end). */
    private function holdersOf(CommonArea $area, DateTimeInterface $start, DateTimeInterface $end): Builder
    {
        return Reservation::query()
            ->where('common_area_id', $area->id)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->where('start_time', '<', $end)
            ->where('end_time', '>', $start);
    }

    /**
     * Runs $write, turning a refusal of reservations_no_overlap into
     * SLOT_TAKEN. Caught outside the transaction: by then it has rolled
     * back (to its savepoint, inside the bot's transaction).
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function guardingOverlaps(callable $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $e) {
            if ($e->getCode() === self::EXCLUSION_VIOLATION) {
                throw $this->slotTaken($e);
            }

            throw $e;
        }
    }

    /** @param  ?QueryException  $refusal  the refusal of the constraint, when it was the database that caught it */
    private function slotTaken(?QueryException $refusal = null): BookingRuleViolation
    {
        return new BookingRuleViolation(BookingRuleViolation::SLOT_TAKEN, 'Esse período já está reservado.', $refusal);
    }

    /** @return list<Slot> */
    private function slotsFor(BookingRules $rules, CarbonImmutable $day): array
    {
        return array_map(function (array $slot) use ($day) {
            $start = $this->at($day, $slot['start']);
            $end = $this->at($day, $slot['end']);

            return new Slot($slot['label'], $start, $end->gt($start) ? $end : $end->addDay());
        }, $rules->slots);
    }

    private function at(CarbonImmutable $day, string $time): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return $day->setTime($hour, $minute);
    }

    /**
     * Whether a reservation of $slot made now respects the advance window:
     * at least min_advance_hours before it starts, and on a day at most
     * max_advance_days after today.
     */
    private function timingViolation(BookingRules $rules, Slot $slot): ?BookingRuleViolation
    {
        if ($slot->start->lt(now()->addHours($rules->minAdvanceHours))) {
            return new BookingRuleViolation(
                BookingRuleViolation::ADVANCE_TOO_SHORT,
                $rules->minAdvanceHours > 0
                    ? "Esse espaço precisa ser reservado com pelo menos {$rules->minAdvanceHours}h de antecedência."
                    : 'Esse período já começou.',
            );
        }

        $lastDay = now()->setTimezone($slot->start->getTimezone())->startOfDay()->addDays($rules->maxAdvanceDays);
        if ($slot->start->startOfDay()->gt($lastDay)) {
            return new BookingRuleViolation(
                BookingRuleViolation::ADVANCE_TOO_LONG,
                "Esse espaço só pode ser reservado com até {$rules->maxAdvanceDays} dias de antecedência.",
            );
        }

        return null;
    }

    /** @param Collection<int, Reservation> $reservations */
    private function overlapsAny(Slot $slot, Collection $reservations): bool
    {
        return $reservations->contains(
            fn (Reservation $reservation) => $reservation->start_time->lt($slot->end) && $reservation->end_time->gt($slot->start),
        );
    }
}
