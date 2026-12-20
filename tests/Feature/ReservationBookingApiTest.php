<?php

use App\Http\Enums\EnumRoleUser;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;

/*
| GET /common-areas/{id}/availability (#41) and POST /reservations (#31),
| both on ReservationBookingService. Clock frozen at 10:00 on Saturday
| 19/12/2026 in Sao Paulo.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->other = Condominium::factory()->create();
    $this->syndic = User::factory()->create();
    $this->client = actingAsSyndic($this->condo, $this->syndic);
    $this->area = CommonArea::factory()->create([
        'condominium_id' => $this->condo->id,
        'booking_rules' => [
            'min_advance_hours' => 0,
            'requires_approval' => true,
            'slots' => [
                ['label' => 'Tarde', 'start' => '13:00', 'end' => '17:00'],
                ['label' => 'Noite', 'start' => '18:00', 'end' => '23:00'],
            ],
        ],
    ]);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
});

function availabilityUri(CommonArea $area, string $query = ''): string
{
    return "/api/v1/common-areas/{$area->id}/availability".($query !== '' ? "?{$query}" : '');
}

/** The body of a booking of the evening of $day for the unit. */
function eveningOf(string $day, array $extra = []): array
{
    return [
        'common_area_id' => test()->area->id,
        'unit_id' => test()->unit->id,
        'start_time' => "{$day}T18:00:00-03:00",
        'end_time' => "{$day}T23:00:00-03:00",
        ...$extra,
    ];
}

describe('availability', function () {
    it('returns the free periods by day with offsets in the condominium zone', function () {
        Reservation::factory()->create([
            'condominium_id' => $this->condo->id,
            'common_area_id' => $this->area->id,
            'status' => 'pending',
            'start_time' => CarbonImmutable::parse('2026-12-20 18:00', 'America/Sao_Paulo'),
            'end_time' => CarbonImmutable::parse('2026-12-20 23:00', 'America/Sao_Paulo'),
        ]);

        $this->client->getJson(availabilityUri($this->area, 'from=2026-12-20&to=2026-12-21'))
            ->assertOk()
            ->assertJsonPath('meta', ['from' => '2026-12-20', 'to' => '2026-12-21', 'timezone' => 'America/Sao_Paulo'])
            ->assertJsonPath('data', [
                ['date' => '2026-12-20', 'slots' => [
                    ['label' => 'Tarde', 'start_time' => '2026-12-20T13:00:00-03:00', 'end_time' => '2026-12-20T17:00:00-03:00'],
                ]],
                ['date' => '2026-12-21', 'slots' => [
                    ['label' => 'Tarde', 'start_time' => '2026-12-21T13:00:00-03:00', 'end_time' => '2026-12-21T17:00:00-03:00'],
                    ['label' => 'Noite', 'start_time' => '2026-12-21T18:00:00-03:00', 'end_time' => '2026-12-21T23:00:00-03:00'],
                ]],
            ]);
    });

    it('defaults to two weeks from today', function () {
        $this->client->getJson(availabilityUri($this->area))
            ->assertOk()
            ->assertJsonPath('meta.from', '2026-12-19')
            ->assertJsonPath('meta.to', '2027-01-01')
            ->assertJsonPath('data.0.date', '2026-12-19')
            ->assertJsonCount(14, 'data');
    });

    it('rejects a reversed or too long range', function (string $query) {
        $this->client->getJson(availabilityUri($this->area, $query))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    })->with([
        'reversed' => ['from=2026-12-20&to=2026-12-19'],
        'over 62 days' => ['from=2026-12-20&to=2027-02-20'],
        'before today, without from' => ['to=2026-12-01'],
        'not a date' => ['from=2026-12-20&to=amanha'],
    ]);

    it('does not show the availability of an area of another condominium', function () {
        $areaB = CommonArea::factory()->create(['condominium_id' => $this->other->id]);

        $this->client->getJson(availabilityUri($areaB))->assertForbidden(); // #45: target is 404.
    });
});

describe('booking rules of the area', function () {
    it('saves fixed periods and the maximum advance, then offers them', function () {
        $this->client->patchJson("/api/v1/common-areas/{$this->area->id}", ['booking_rules' => [
            'min_advance_hours' => 0,
            'max_advance_days' => 1,
            'slots' => [['label' => 'Manhã', 'start' => '08:00', 'end' => '12:00']],
        ]])->assertOk();

        $this->client->getJson(availabilityUri($this->area, 'from=2026-12-19&to=2026-12-25'))
            ->assertOk()
            ->assertJsonPath('data.0.date', '2026-12-20')
            ->assertJsonPath('data.0.slots.0.label', 'Manhã')
            ->assertJsonCount(1, 'data');
    });

    it('rejects a period without a valid time', function () {
        $this->client->patchJson("/api/v1/common-areas/{$this->area->id}", ['booking_rules' => [
            'slots' => [['label' => 'Noite', 'start' => '18h', 'end' => '23:00']],
        ]])->assertUnprocessable()->assertJsonValidationErrors('booking_rules.slots.0.start');
    });

    it('saves and clears the capacity of the area', function () {
        $this->client->patchJson("/api/v1/common-areas/{$this->area->id}", ['capacity' => 40])
            ->assertOk()
            ->assertJsonPath('data.capacity', 40);

        $this->client->patchJson("/api/v1/common-areas/{$this->area->id}", ['capacity' => null])
            ->assertOk()
            ->assertJsonPath('data.capacity', null);

        $this->client->patchJson("/api/v1/common-areas/{$this->area->id}", ['capacity' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('capacity');
    });
});

describe('store', function () {
    it('books a period for a unit, confirmed and with a protocol, for its resident', function () {
        $resident = User::factory()->create();
        Membership::factory()->resident()->create([
            'user_id' => $resident->id,
            'condominium_id' => $this->condo->id,
            'unit_id' => $this->unit->id,
        ]);

        $this->client->postJson('/api/v1/reservations', eveningOf('2026-12-21', ['notes' => 'Aniversário']))
            ->assertCreated()
            ->assertJsonPath('data.protocol', 'RS-1')
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.unit.id', $this->unit->id)
            ->assertJsonPath('data.user.id', $resident->id)
            ->assertJsonPath('data.notes', 'Aniversário');

        $reservation = Reservation::sole();
        expect($reservation->start_time->utc()->format('Y-m-d H:i'))->toBe('2026-12-21 21:00')
            ->and($reservation->decided_by)->toBe($this->syndic->id);
    });

    it('records the syndic when the unit has no resident', function () {
        $this->client->postJson('/api/v1/reservations', eveningOf('2026-12-21'))->assertCreated();

        expect(Reservation::sole()->user_id)->toBe($this->syndic->id);
    });

    it('reads times without an offset in the condominium zone', function () {
        $this->client->postJson('/api/v1/reservations', eveningOf('2026-12-21', [
            'start_time' => '2026-12-21 18:00',
            'end_time' => '2026-12-21 23:00',
        ]))->assertCreated();

        expect(Reservation::sole()->start_time->utc()->format('H:i'))->toBe('21:00');
    });

    it('answers a broken rule with 422 and its code', function (array $body, string $code) {
        Reservation::factory()->create([
            'condominium_id' => $this->condo->id,
            'common_area_id' => $this->area->id,
            'status' => 'confirmed',
            'start_time' => CarbonImmutable::parse('2026-12-22 17:30', 'America/Sao_Paulo'),
            'end_time' => CarbonImmutable::parse('2026-12-22 23:30', 'America/Sao_Paulo'),
        ]);

        $this->client->postJson('/api/v1/reservations', array_merge(eveningOf('2026-12-21'), $body))
            ->assertUnprocessable()
            ->assertJsonPath('code', $code)
            ->assertJsonValidationErrors('start_time');

        expect(Reservation::count())->toBe(1);
    })->with([
        'overlap' => [['start_time' => '2026-12-22T18:00:00-03:00', 'end_time' => '2026-12-22T23:00:00-03:00'], 'SLOT_TAKEN'],
        'not a period' => [['start_time' => '2026-12-21T18:00:00-03:00', 'end_time' => '2026-12-21T22:00:00-03:00'], 'INVALID_SLOT'],
        'already started' => [['start_time' => '2026-12-18T18:00:00-03:00', 'end_time' => '2026-12-18T23:00:00-03:00'], 'ADVANCE_TOO_SHORT'],
    ]);

    it('rejects a user who is not of the unit', function () {
        $stranger = User::factory()->create();

        $this->client->postJson('/api/v1/reservations', eveningOf('2026-12-21', ['user_id' => $stranger->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');
    });

    it('answers 422, not 500, to a unit_id that is not a UUID with a user_id', function (mixed $unitId) {
        $this->client->postJson('/api/v1/reservations', eveningOf('2026-12-21', [
            'unit_id' => $unitId,
            'user_id' => User::factory()->create()->id,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unit_id', 'user_id']);
    })->with(['not-a-uuid' => 'abc', 'array' => [['x']]]);

    it('cannot book an area or a unit of another condominium', function (string $field) {
        $ids = [
            'common_area_id' => fn () => CommonArea::factory()->create(['condominium_id' => $this->other->id])->id,
            'unit_id' => fn () => Unit::factory()->create(['condominium_id' => $this->other->id])->id,
        ];

        $this->client->postJson('/api/v1/reservations', eveningOf('2026-12-21', [$field => $ids[$field]()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        expect(Reservation::count())->toBe(0);
    })->with(['common_area_id', 'unit_id']);

    it('is only for the syndic', function () {
        $admin = User::factory()->create();
        Membership::factory()->role(EnumRoleUser::COMPANY_ADMIN)->create([
            'user_id' => $admin->id,
            'condominium_id' => $this->condo->id,
        ]);

        actingAsJwt($admin, ['X-Condo-Id' => $this->condo->id])
            ->postJson('/api/v1/reservations', eveningOf('2026-12-21'))
            ->assertForbidden();

        expect(Reservation::count())->toBe(0);
    });
});
