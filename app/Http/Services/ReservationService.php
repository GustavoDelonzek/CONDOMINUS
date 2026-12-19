<?php

namespace App\Http\Services;

use App\Http\Enums\EnumRoleUser;
use App\Models\Reservation;
use App\Support\ListingFilters;
use App\Support\ProtocolNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class ReservationService
{
    private const ALLOWED_TRANSITIONS = [
        'pending' => ['confirmed', 'denied', 'canceled'],
        'confirmed' => ['canceled', 'completed'],
    ];

    /** Statuses a reservation can have, in the order of the tabs (#53). */
    public const STATUSES = ['pending', 'confirmed', 'canceled', 'completed', 'denied'];

    public function getAllReservations(array $filters): LengthAwarePaginator
    {
        $query = $this->filteredQuery($filters)
            ->with(['commonArea', 'unit', 'user']);

        if ($status = data_get($filters, 'status')) {
            $query->where('status', $status);
        }

        return $query->orderBy('start_time', 'desc')
            ->orderBy('number', 'desc')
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

    public function updateStatus(Reservation $reservation, array $data): Reservation
    {
        $membership = data_get($data, 'membership');

        if ($membership->condominium_id !== $reservation->condominium_id || $membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        $nextStatus = data_get($data, 'status');
        $allowed = self::ALLOWED_TRANSITIONS[$reservation->status] ?? [];

        if (! in_array($nextStatus, $allowed, true)) {
            throw new UnprocessableEntityHttpException(
                "Invalid status transition from \"{$reservation->status}\" to \"{$nextStatus}\"."
            );
        }

        $reservation->update(['status' => $nextStatus]);

        return $reservation->fresh(['commonArea', 'unit', 'user']);
    }
}
