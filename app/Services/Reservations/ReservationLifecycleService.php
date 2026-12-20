<?php

namespace App\Services\Reservations;

use App\Enums\ReservationStatus;
use App\Exceptions\ApiErrorCode;
use App\Exceptions\CodedUnprocessableEntityHttpException;
use App\Models\CommonArea;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Every change of status of a reservation (#42) goes through transition():
 * the decision of the syndic in the panel, the cancellation by the
 * resident (#28) and the scheduler (expired, completed). The order of the
 * statuses is in ReservationStatus.
 */
class ReservationLifecycleService
{
    public function __construct(
        private readonly ReservationBookingService $booking,
        private readonly ReservationNotifier $notifier,
    ) {}

    /**
     * Moves the reservation to $next, under a lock on its row, so the
     * scheduler and the syndic cannot both decide it: the second one finds
     * the new status and is refused. A denial needs a reason; a decision
     * records who and when, a cancellation too, apart.
     *
     * @throws UnprocessableEntityHttpException invalid transition, or a denial without a reason
     */
    public function transition(Reservation $reservation, ReservationStatus $next, ?User $actor = null, ?string $reason = null): Reservation
    {
        $reason = ($reason = trim((string) $reason)) === '' ? null : $reason;

        if ($next === ReservationStatus::DENIED && $reason === null) {
            throw new CodedUnprocessableEntityHttpException(ApiErrorCode::DENIAL_REASON_REQUIRED, 'A reason is required to deny a reservation.');
        }

        return DB::transaction(function () use ($reservation, $next, $actor, $reason) {
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $current = $locked->statusEnum();

            if (! $current->canTransitionTo($next)) {
                throw new CodedUnprocessableEntityHttpException(
                    ApiErrorCode::INVALID_STATUS_TRANSITION,
                    "Invalid status transition from \"{$current->value}\" to \"{$next->value}\"."
                );
            }

            $stamps = match ($next) {
                ReservationStatus::CONFIRMED, ReservationStatus::DENIED => [
                    'decided_at' => now(),
                    'decided_by' => $actor?->id,
                    'decision_reason' => $reason,
                ],
                ReservationStatus::CANCELED => [
                    'canceled_at' => now(),
                    'canceled_by' => $actor?->id,
                    'cancel_reason' => $reason,
                ],
                default => [],
            };

            $locked->update(['status' => $next->value, ...$stamps]);

            return $reservation->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * The resident cancels a reservation of theirs (#28 calls it from the
     * bot). A pending one, until it starts; a confirmed one, until
     * cancel_until_hours (booking rules of the area) before it starts.
     *
     * @throws BookingRuleViolation NOT_CANCELABLE or CANCEL_TOO_LATE
     */
    public function cancelByResident(Reservation $reservation, User $resident): Reservation
    {
        return DB::transaction(function () use ($reservation, $resident) {
            // Checked again under the row lock: the syndic may have confirmed
            // a pending one in between, which brings in cancel_until_hours.
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $this->assertCancelableByResident($locked, $resident);

            try {
                return $this->transition($reservation, ReservationStatus::CANCELED, $resident);
            } catch (UnprocessableEntityHttpException) {
                // Decided or expired in the meantime.
                throw new BookingRuleViolation(BookingRuleViolation::NOT_CANCELABLE, 'Essa reserva não pode mais ser cancelada.');
            }
        });
    }

    /**
     * The checks of cancelByResident(), without cancelling: the bot asks
     * them before offering "Cancelar reserva" (#28).
     *
     * @throws BookingRuleViolation NOT_CANCELABLE or CANCEL_TOO_LATE
     */
    public function assertCancelableByResident(Reservation $reservation, User $resident): void
    {
        $status = $reservation->statusEnum();

        if ($reservation->user_id !== $resident->id
            || ! in_array($status, [ReservationStatus::PENDING, ReservationStatus::CONFIRMED], true)
            || $reservation->start_time->lte(now())) {
            throw new BookingRuleViolation(BookingRuleViolation::NOT_CANCELABLE, 'Essa reserva não pode mais ser cancelada.');
        }

        if ($status === ReservationStatus::CONFIRMED) {
            $hours = $this->booking->rules(CommonArea::withTrashed()->findOrFail($reservation->common_area_id))->cancelUntilHours;

            if ($reservation->start_time->lt(now()->addHours($hours))) {
                throw new BookingRuleViolation(
                    BookingRuleViolation::CANCEL_TOO_LATE,
                    "Essa reserva só pode ser cancelada com pelo menos {$hours}h de antecedência. Fale com o síndico.",
                );
            }
        }
    }

    /**
     * Pending reservations without a decision past their deadline: the
     * configured hours after the request (reservations.pending_expires_after_hours)
     * or the start of the period, whichever comes first.
     */
    public function overduePending(): Builder
    {
        $hours = (int) config('reservations.pending_expires_after_hours');

        return Reservation::query()
            ->where('status', ReservationStatus::PENDING->value)
            ->where(fn (Builder $query) => $query
                ->where('created_at', '<=', CarbonImmutable::now()->subHours($hours))
                ->orWhere('start_time', '<=', CarbonImmutable::now()));
    }

    /** Confirmed reservations whose period is over. */
    public function finished(): Builder
    {
        return Reservation::query()
            ->where('status', ReservationStatus::CONFIRMED->value)
            ->where('end_time', '<=', CarbonImmutable::now());
    }

    /** @return int how many expired */
    public function expirePending(): int
    {
        return $this->moveAll($this->overduePending(), ReservationStatus::EXPIRED);
    }

    /** @return int how many completed */
    public function completeFinished(): int
    {
        return $this->moveAll($this->finished(), ReservationStatus::COMPLETED);
    }

    /**
     * One transition per reservation, so each is checked under its lock,
     * and each resident is told (#16: expired). One decided meanwhile is
     * skipped.
     */
    private function moveAll(Builder $query, ReservationStatus $next): int
    {
        $moved = 0;

        $query->chunkById(200, function ($reservations) use ($next, &$moved) {
            foreach ($reservations as $reservation) {
                $previous = $reservation->statusEnum();

                try {
                    $this->transition($reservation, $next);
                    $moved++;
                } catch (UnprocessableEntityHttpException) {
                    // Decided by the syndic between the query and the lock.
                    continue;
                }

                $this->notifier->statusChanged($reservation, $previous);
            }
        });

        return $moved;
    }
}
