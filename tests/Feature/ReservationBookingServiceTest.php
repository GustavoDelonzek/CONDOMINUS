<?php

use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Services\Reservations\BookingRules;
use App\Services\Reservations\BookingRuleViolation;
use App\Services\Reservations\ReservationBookingService;
use App\Services\Reservations\Slot;
use Carbon\CarbonImmutable;

/*
| ReservationBookingService (#41): periods, availability and booking under
| the area's rules, in the condominium's zone. Clock frozen at 10:00 on
| Saturday 19/12/2026 in Sao Paulo.
*/

const SP = 'America/Sao_Paulo';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', SP));
    $this->condo = Condominium::factory()->create(['timezone' => SP]);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->user = User::factory()->create();
    $this->service = app(ReservationBookingService::class);
});

function areaWith(array $rules): CommonArea
{
    return CommonArea::factory()->create(['condominium_id' => test()->condo->id, 'booking_rules' => $rules]);
}

function local(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, SP);
}

function reserve(CommonArea $area, string $start, string $end, string $status = 'confirmed', ?string $unitId = null): Reservation
{
    return Reservation::factory()->create([
        'condominium_id' => $area->condominium_id,
        'common_area_id' => $area->id,
        'unit_id' => $unitId ?? Unit::factory()->create(['condominium_id' => $area->condominium_id])->id,
        'status' => $status,
        'start_time' => local($start),
        'end_time' => local($end),
    ]);
}

/** @param array<string, list<Slot>> $availability */
function describeAvailability(array $availability): array
{
    return array_map(fn (array $slots) => array_map(fn (Slot $slot) => $slot->describe(), $slots), $availability);
}

function bookSlot(CommonArea $area, string $start, string $end, ?string $confirmedBy = null): Reservation
{
    return test()->service->book($area, test()->unit->id, test()->user->id, local($start), local($end), $confirmedBy);
}

function violationOf(Closure $booking): ?string
{
    try {
        $booking();
    } catch (BookingRuleViolation $violation) {
        return $violation->reason;
    }

    return null;
}

describe('rules', function () {
    it('defaults to one whole-day period from opening to closing time', function () {
        $rules = BookingRules::from(['opens_at' => '10:00', 'closes_at' => '20:00', 'min_advance_hours' => null]);

        expect($rules->slots)->toBe([['label' => 'Dia inteiro', 'start' => '10:00', 'end' => '20:00']])
            ->and($rules->minAdvanceHours)->toBe(24)
            ->and($rules->maxAdvanceDays)->toBe(60)
            ->and($rules->maxPerUnitPerMonth)->toBeNull()
            ->and($rules->requiresApproval)->toBeFalse();
    });

    it('uses 08:00 to 22:00 for an area without hours', function () {
        expect(BookingRules::from(null)->slots)->toBe([['label' => 'Dia inteiro', 'start' => '08:00', 'end' => '22:00']]);
    });

    it('orders the periods by start and ends one that crosses midnight the next day', function () {
        $area = areaWith(['slots' => [
            ['label' => 'Noite', 'start' => '20:00', 'end' => '02:00'],
            ['label' => 'Tarde', 'start' => '13:00', 'end' => '17:00'],
        ]]);

        $slots = $this->service->slotsOn($area, '2026-12-25');

        expect(array_map(fn (Slot $slot) => $slot->label, $slots))->toBe(['Tarde', 'Noite'])
            ->and($slots[1]->end->equalTo(local('2026-12-26 02:00')))->toBeTrue();
    });
});

describe('availability', function () {
    it('lists the free periods by day inside the advance window', function () {
        $area = areaWith(['min_advance_hours' => 24, 'max_advance_days' => 3]);

        // 20/12 08:00 is 22h away; 23/12 is past the 3 days.
        expect(array_keys($this->service->availability($area, '2026-12-19', '2026-12-25')))
            ->toBe(['2026-12-21', '2026-12-22']);
    });

    it('drops periods overlapping a pending or confirmed reservation, not others', function () {
        $area = areaWith(['min_advance_hours' => 0, 'slots' => [
            ['label' => 'Tarde', 'start' => '13:00', 'end' => '17:00'],
            ['label' => 'Noite', 'start' => '18:00', 'end' => '23:00'],
        ]]);
        reserve($area, '2026-12-20 17:30', '2026-12-20 23:30'); // wraps the evening
        reserve($area, '2026-12-21 16:00', '2026-12-21 18:30', 'pending'); // overlaps both
        reserve($area, '2026-12-22 13:00', '2026-12-22 17:00', 'canceled');
        reserve($area, '2026-12-22 17:00', '2026-12-22 18:00'); // between them: [) touches neither

        expect(describeAvailability($this->service->availability($area, '2026-12-20', '2026-12-22')))->toBe([
            '2026-12-20' => ['Tarde (13:00–17:00)'],
            '2026-12-22' => ['Tarde (13:00–17:00)', 'Noite (18:00–23:00)'],
        ]);
    });

    it('bounds taken reservations by the latest end, not by the last slot', function () {
        $area = areaWith(['min_advance_hours' => 0, 'slots' => [
            ['label' => 'Integral', 'start' => '08:00', 'end' => '23:00'],
            ['label' => 'Tarde', 'start' => '13:00', 'end' => '18:00'],
        ]]);
        reserve($area, '2026-12-20 19:00', '2026-12-20 21:00'); // after the last slot by start

        expect(describeAvailability($this->service->availability($area, '2026-12-20', '2026-12-20')))->toBe([
            '2026-12-20' => ['Tarde (13:00–18:00)'],
        ]);
    });

    it('ignores reservations of another area', function () {
        $area = areaWith(['min_advance_hours' => 0]);
        reserve(areaWith([]), '2026-12-20 08:00', '2026-12-20 22:00');

        expect(array_keys($this->service->availability($area, '2026-12-20', '2026-12-20')))->toBe(['2026-12-20']);
    });

    it('is empty for an inactive area', function () {
        $area = areaWith(['min_advance_hours' => 0]);
        $area->update(['is_active' => false]);

        expect($this->service->availability($area, '2026-12-20', '2026-12-25'))->toBe([]);
    });
});

describe('book', function () {
    it('books a period, pending when the area requires approval', function () {
        $area = areaWith(['requires_approval' => true]);

        $reservation = bookSlot($area, '2026-12-21 08:00', '2026-12-21 22:00');

        expect($reservation->fresh())
            ->status->toBe('pending')
            ->protocol->toBe('RS-1')
            ->condominium_id->toBe($this->condo->id)
            ->unit_id->toBe($this->unit->id)
            ->user_id->toBe($this->user->id)
            ->decided_by->toBeNull();
    });

    it('confirms a booking made by the syndic, recording who decided', function () {
        $syndic = User::factory()->create();
        $area = areaWith(['requires_approval' => true]);

        expect(bookSlot($area, '2026-12-21 08:00', '2026-12-21 22:00', $syndic->id)->fresh())
            ->status->toBe('confirmed')
            ->decided_by->toBe($syndic->id)
            ->decided_at->not->toBeNull();
    });

    it('refuses start and end that are not a period of the area', function () {
        $area = areaWith(['min_advance_hours' => 0]);

        expect(violationOf(fn () => bookSlot($area, '2026-12-21 09:00', '2026-12-21 22:00')))->toBe(BookingRuleViolation::INVALID_SLOT);
    });

    it('refuses a period inside the minimum advance or past the maximum', function () {
        $area = areaWith(['min_advance_hours' => 24, 'max_advance_days' => 5]);

        expect(violationOf(fn () => bookSlot($area, '2026-12-20 08:00', '2026-12-20 22:00')))->toBe(BookingRuleViolation::ADVANCE_TOO_SHORT)
            ->and(violationOf(fn () => bookSlot($area, '2026-12-25 08:00', '2026-12-25 22:00')))->toBe(BookingRuleViolation::ADVANCE_TOO_LONG)
            ->and(Reservation::count())->toBe(0);
    });

    it('refuses a period overlapping a pending reservation that wraps it', function () {
        $area = areaWith(['min_advance_hours' => 0]);
        reserve($area, '2026-12-21 07:00', '2026-12-21 23:00', 'pending');

        expect(violationOf(fn () => bookSlot($area, '2026-12-21 08:00', '2026-12-21 22:00')))->toBe(BookingRuleViolation::SLOT_TAKEN)
            ->and(Reservation::count())->toBe(1);
    });

    it('counts the monthly limit by the month in the condominium zone', function () {
        $area = areaWith(['min_advance_hours' => 0, 'max_reservations_per_unit_per_month' => 1, 'slots' => [
            ['label' => 'Noite', 'start' => '22:00', 'end' => '23:30'],
        ]]);
        // 31/12 22:00 local is already January in UTC, but counts for December.
        reserve($area, '2026-12-31 22:00', '2026-12-31 23:30', 'completed', $this->unit->id);

        expect(violationOf(fn () => bookSlot($area, '2026-12-20 22:00', '2026-12-20 23:30')))->toBe(BookingRuleViolation::MONTHLY_LIMIT)
            ->and(bookSlot($area, '2027-01-02 22:00', '2027-01-02 23:30')->status)->toBe('confirmed');
    });

    it('does not count denied or canceled reservations toward the monthly limit', function () {
        $area = areaWith(['min_advance_hours' => 0, 'max_reservations_per_unit_per_month' => 1]);
        reserve($area, '2026-12-22 08:00', '2026-12-22 22:00', 'denied', $this->unit->id);
        reserve($area, '2026-12-23 08:00', '2026-12-23 22:00', 'canceled', $this->unit->id);

        expect(bookSlot($area, '2026-12-21 08:00', '2026-12-21 22:00')->exists)->toBeTrue();
    });

    it('refuses an inactive area', function () {
        $area = areaWith(['min_advance_hours' => 0]);
        $area->update(['is_active' => false]);

        expect(violationOf(fn () => bookSlot($area, '2026-12-21 08:00', '2026-12-21 22:00')))->toBe(BookingRuleViolation::AREA_INACTIVE);
    });

    it('refuses a unit of another condominium', function () {
        $area = areaWith(['min_advance_hours' => 0]);
        $foreign = Unit::factory()->create();

        expect(fn () => $this->service->book($area, $foreign->id, $this->user->id, local('2026-12-21 08:00'), local('2026-12-21 22:00')))
            ->toThrow(InvalidArgumentException::class);
        expect(Reservation::count())->toBe(0);
    });
});
