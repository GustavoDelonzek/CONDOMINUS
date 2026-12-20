<?php

namespace App\Http\Services;

use App\Enums\ReservationStatus;
use App\Http\Enums\EnumRoleUser;
use App\Models\CommonArea;
use App\Models\Membership;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Reservations\ReservationBookingService;
use App\Services\Reservations\ReservationLifecycleService;
use App\Services\Reservations\ReservationNotifier;
use App\Support\ListingFilters;
use App\Support\ProtocolNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class ReservationService
{
    /**
     * Statuses a reservation can have, in the order of the tabs (#53);
     * expired and blocked came with the lifecycle (#42).
     */
    public const STATUSES = ['pending', 'confirmed', 'canceled', 'completed', 'denied', 'expired', 'blocked'];

    public function __construct(
        private readonly ReservationBookingService $booking,
        private readonly ReservationLifecycleService $lifecycle,
        private readonly ReservationNotifier $notifier,
    ) {}

    public function getAllReservations(array $filters): LengthAwarePaginator
    {
        $query = $this->filteredQuery($filters)
            ->with($this->relations(data_get($filters, 'membership')->condominium_id));

        if ($status = data_get($filters, 'status')) {
            $query->where('status', $status);
        }

        // Latest start first by default, soonest first with sort=oldest (#71).
        // The number breaks ties for a stable pagination.
        $direction = data_get($filters, 'sort') === 'oldest' ? 'asc' : 'desc';

        return $query->orderBy('start_time', $direction)
            ->orderBy('number', $direction)
            ->paginate((int) data_get($filters, 'per_page', 15));
    }

    /**
     * Reservations per status for the tabs (#53): every filter but the
     * status itself.
     *
     * @return array<string, int>
     */
    public function countsByStatus(array $filters): array
    {
        return ListingFilters::countsByStatus($this->filteredQuery($filters), self::STATUSES);
    }

    /**
     * The condominium of the session and the filters of the listing,
     * except status and order (#53). The period is the day of the
     * reservation (start_time), not when it was requested.
     */
    private function filteredQuery(array $filters): Builder
    {
        $condominiumId = data_get($filters, 'membership')->condominium_id;

        $query = Reservation::query()->where('condominium_id', $condominiumId);

        if ($commonAreaId = data_get($filters, 'common_area_id')) {
            $query->where('common_area_id', $commonAreaId);
        }

        ListingFilters::period($query, 'start_time', $condominiumId, data_get($filters, 'date_from'), data_get($filters, 'date_to'));
        ListingFilters::overlapping($query, 'start_time', 'end_time', $condominiumId, data_get($filters, 'overlaps_from'), data_get($filters, 'overlaps_to'));

        if (($search = trim((string) data_get($filters, 'search'))) !== '') {
            $number = ListingFilters::protocolNumber($search, ProtocolNumber::RESERVATION);
            $like = ListingFilters::contains($search);

            $query->where(function (Builder $query) use ($number, $like) {
                $query->whereHas('unit', fn (Builder $unit) => $unit->where('number', 'ilike', $like));

                if ($number !== null) {
                    $query->orWhere('number', $number);
                }
            });
        }

        return $query;
    }

    /**
     * A reservation made by the syndic in the panel (#31), under the same
     * rules as the bot (ReservationBookingService). The syndic decides it,
     * so it is born confirmed. Without user_id, it is recorded for a
     * resident of the unit, so the resident finds it by protocol; for the
     * syndic when the unit has none.
     */
    public function store(array $data): Reservation
    {
        $membership = data_get($data, 'membership');

        if ($membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        $area = CommonArea::where('condominium_id', $membership->condominium_id)->findOrFail($data['common_area_id']);
        $timezone = $this->booking->timezone($area);

        $reservation = $this->booking->book(
            $area,
            $data['unit_id'],
            data_get($data, 'user_id') ?? $this->residentOf($membership->condominium_id, $data['unit_id']) ?? $membership->user_id,
            CarbonImmutable::parse($data['start_time'], $timezone),
            CarbonImmutable::parse($data['end_time'], $timezone),
            confirmedBy: $membership->user_id,
            notes: data_get($data, 'notes'),
        );

        return $reservation->fresh($this->relations($reservation->condominium_id));
    }

    /**
     * Loaded for ReservationResource; latestNotification is the notice to the
     * resident (#16), the user's links give the name this condominium uses (#80).
     */
    private function relations(string $condominiumId): array
    {
        return ['commonArea', 'unit', 'latestNotification', ...User::withMembershipsIn($condominiumId)];
    }

    /** The resident of the unit (the landlord when no resident), if any. */
    private function residentOf(string $condominiumId, string $unitId): ?string
    {
        return Membership::query()
            ->where('condominium_id', $condominiumId)
            ->where('unit_id', $unitId)
            ->where('is_active', true)
            ->whereIn('role', [EnumRoleUser::RESIDENT->value, EnumRoleUser::LANDLORD->value])
            ->orderByRaw('role = ? desc', [EnumRoleUser::RESIDENT->value])
            ->orderBy('created_at')
            ->value('user_id');
    }

    /**
     * The syndic decides a reservation in the panel (#42): confirm, deny
     * (reason required), cancel (reason optional; a block is lifted this
     * way) or mark it completed. Through ReservationLifecycleService.
     * The resident is told, unless notify_resident is false (#16).
     */
    public function updateStatus(Reservation $reservation, array $data): Reservation
    {
        $membership = data_get($data, 'membership');

        if ($membership->condominium_id !== $reservation->condominium_id || $membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        $previous = $reservation->statusEnum();

        $this->lifecycle->transition(
            $reservation,
            ReservationStatus::from(data_get($data, 'status')),
            User::find($membership->user_id),
            data_get($data, 'reason'),
        );

        if (data_get($data, 'notify_resident') ?? true) {
            $this->notifier->statusChanged($reservation, $previous);
        }

        return $reservation->fresh($this->relations($reservation->condominium_id));
    }

    /**
     * The syndic blocks a common area for a period (#42): maintenance or
     * an event of the condominium.
     */
    public function block(CommonArea $area, array $data): Reservation
    {
        $membership = data_get($data, 'membership');

        if ($membership->condominium_id !== $area->condominium_id || $membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        $timezone = $this->booking->timezone($area);
        $end = CarbonImmutable::parse($data['end_time'], $timezone);

        // Here, not in the request: a time without an offset is local to the
        // condominium, and the request would read it in the app's zone.
        if ($end->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['end_time' => 'O bloqueio precisa terminar no futuro.']);
        }

        $reservation = $this->booking->block(
            $area,
            CarbonImmutable::parse($data['start_time'], $timezone),
            $end,
            $membership->user_id,
            data_get($data, 'reason'),
        );

        return $reservation->fresh($this->relations($reservation->condominium_id));
    }
}
