<?php

namespace App\Http\Services;

use App\Filters\CommonAreaFilter;
use App\Http\Enums\EnumRoleUser;
use App\Models\CommonArea;
use App\Models\Membership;
use App\Services\Reservations\ReservationBookingService;
use App\Services\Reservations\Slot;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class CommonAreaService
{
    /** Days of the availability when the request gives no end. */
    private const AVAILABILITY_DAYS = 14;

    /** Longest range of one availability request, in days. */
    public const AVAILABILITY_MAX_DAYS = 62;

    public function __construct(private readonly ReservationBookingService $booking) {}

    public function getAllCommonAreas(array $filters): LengthAwarePaginator
    {
        $condoId = data_get($filters, 'membership.condominium_id');

        $query = (new CommonAreaFilter(CommonArea::query()->where('condominium_id', $condoId)))->applyFilters();

        return $query->paginate((int) data_get($filters, 'per_page', 15));
    }

    public function store(array $data)
    {
        $membership = data_get($data, 'membership');

        if ($membership->condominium_id !== $data['condominium_id'] || $membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        return CommonArea::create(collect($data)->except(['membership'])->toArray());
    }

    public function update(CommonArea $commonArea, array $data): CommonArea
    {
        $membership = data_get($data, 'membership');

        if ($membership->condominium_id !== $commonArea->condominium_id || $membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        $commonArea->update(collect($data)->except(['membership'])->toArray());

        return $commonArea->fresh();
    }

    public function show(CommonArea $commonArea, Membership $membership): CommonArea
    {
        if ($commonArea->condominium_id !== $membership->condominium_id) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        return $commonArea;
    }

    public function destroy(CommonArea $commonArea, Membership $membership): bool
    {
        if ($commonArea->condominium_id !== $membership->condominium_id || $membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        return $commonArea->delete();
    }

    /**
     * Free periods of the area (#41), by day in the condominium's zone.
     * Without "from", from today; without "to", two weeks.
     *
     * @return array{from: string, to: string, timezone: string, days: list<array{date: string, slots: list<array>}>}
     */
    public function availability(CommonArea $commonArea, array $filters): array
    {
        $membership = data_get($filters, 'membership');

        if ($commonArea->condominium_id !== $membership->condominium_id) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        $timezone = $this->booking->timezone($commonArea);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', data_get($filters, 'from') ?? now($timezone)->format('Y-m-d'), $timezone);
        $to = ($to = data_get($filters, 'to'))
            ? CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone)
            : $from->addDays(self::AVAILABILITY_DAYS - 1);

        if ($to->lt($from)) {
            throw ValidationException::withMessages(['to' => 'A data final deve ser igual ou posterior à data inicial.']);
        }
        if ($from->diffInDays($to) >= self::AVAILABILITY_MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'O período pode ter no máximo '.self::AVAILABILITY_MAX_DAYS.' dias.']);
        }

        $days = [];
        foreach ($this->booking->availability($commonArea, $from->format('Y-m-d'), $to->format('Y-m-d')) as $date => $slots) {
            $days[] = ['date' => $date, 'slots' => array_map(fn (Slot $slot) => $slot->toArray(), $slots)];
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'timezone' => $timezone,
            'days' => $days,
        ];
    }
}
