<?php

use App\Enums\ReservationStatus;
use App\Http\Enums\EnumRoleUser;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Services\Reservations\BookingRuleViolation;
use App\Services\Reservations\ReservationBookingService;
use App\Services\Reservations\ReservationLifecycleService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Lifecycle of a reservation (#42) and the database guard against double
| booking (#10). Clock frozen at 10:00 on Saturday 19/12/2026 in Sao Paulo.
| The race itself is in ReservationRaceTest.
*/

const LIFE_SP = 'America/Sao_Paulo';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', LIFE_SP));
    $this->condo = Condominium::factory()->create(['timezone' => LIFE_SP]);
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
    $this->resident = User::factory()->create();
    $this->lifecycle = app(ReservationLifecycleService::class);
});

function lifeAt(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, LIFE_SP);
}

/** A reservation of the area from $start to $end (local times). */
function lifeReservation(string $start, string $end, string $status = 'pending', array $extra = []): Reservation
{
    return Reservation::factory()->create([
        'condominium_id' => test()->condo->id,
        'common_area_id' => test()->area->id,
        'unit_id' => test()->unit->id,
        'user_id' => test()->resident->id,
        'start_time' => lifeAt($start),
        'end_time' => lifeAt($end),
        'status' => $status,
        ...$extra,
    ]);
}

/** The SQLSTATE of the query, or null when it passes. */
function sqlstateOf(Closure $query): ?string
{
    try {
        DB::transaction($query);
    } catch (QueryException $e) {
        return $e->getCode();
    }

    return null;
}

describe('status order', function () {
    it('lets each status go only where the lifecycle allows', function () {
        $next = fn (ReservationStatus $status) => array_map(fn ($s) => $s->value, $status->allowedTransitions());

        expect($next(ReservationStatus::PENDING))->toBe(['confirmed', 'denied', 'canceled', 'expired'])
            ->and($next(ReservationStatus::CONFIRMED))->toBe(['canceled', 'completed'])
            ->and($next(ReservationStatus::BLOCKED))->toBe(['canceled'])
            ->and($next(ReservationStatus::DENIED))->toBe([])
            ->and($next(ReservationStatus::CANCELED))->toBe([])
            ->and($next(ReservationStatus::COMPLETED))->toBe([])
            ->and($next(ReservationStatus::EXPIRED))->toBe([]);
    });

    it('holds the period only while pending, confirmed or blocked, as the constraint does', function () {
        expect(ReservationStatus::values(ReservationStatus::holding()))
            ->toBe(['pending', 'confirmed', 'blocked']);
    });

    it('labels the new statuses in Portuguese', function () {
        expect(ReservationStatus::EXPIRED->label())->toBe('Expirada')
            ->and(ReservationStatus::BLOCKED->label())->toBe('Bloqueada');
    });
});

describe('database guard (#10)', function () {
    it('refuses an overlapping reservation that holds the period, whatever writes it', function (string $first, string $second) {
        lifeReservation('2026-12-21 18:00', '2026-12-21 23:00', $first);

        expect(sqlstateOf(fn () => lifeReservation('2026-12-21 20:00', '2026-12-22 01:00', $second)))->toBe('23P01');
    })->with([
        'pending x pending' => ['pending', 'pending'],
        'confirmed x pending' => ['confirmed', 'pending'],
        'blocked x confirmed' => ['blocked', 'confirmed'],
    ]);

    it('refuses one that wraps an existing reservation', function () {
        lifeReservation('2026-12-21 18:00', '2026-12-21 19:00', 'confirmed');

        expect(sqlstateOf(fn () => lifeReservation('2026-12-21 13:00', '2026-12-21 23:00')))->toBe('23P01');
    });

    it('accepts back-to-back periods, other areas, and reservations that no longer hold the period', function () {
        lifeReservation('2026-12-21 13:00', '2026-12-21 18:00', 'confirmed');
        lifeReservation('2026-12-21 18:00', '2026-12-21 23:00', 'confirmed'); // [): touches, no overlap
        foreach (['canceled', 'denied', 'expired', 'completed'] as $status) {
            lifeReservation('2026-12-21 13:00', '2026-12-21 23:00', $status);
        }
        $deleted = lifeReservation('2026-12-22 13:00', '2026-12-22 23:00', 'confirmed');
        $deleted->delete();
        lifeReservation('2026-12-22 13:00', '2026-12-22 23:00', 'confirmed');
        Reservation::factory()->create([
            'condominium_id' => $this->condo->id,
            'start_time' => lifeAt('2026-12-21 13:00'),
            'end_time' => lifeAt('2026-12-21 23:00'),
            'status' => 'confirmed',
        ]);

        expect(Reservation::count())->toBe(8);
    });

    it('refuses an empty period, an unknown status and a reservation without unit that is not a block', function () {
        expect(sqlstateOf(fn () => lifeReservation('2026-12-21 18:00', '2026-12-21 18:00')))->toBe('23514')
            ->and(sqlstateOf(fn () => lifeReservation('2026-12-21 18:00', '2026-12-21 19:00', 'approved')))->toBe('23514')
            ->and(sqlstateOf(fn () => lifeReservation('2026-12-21 18:00', '2026-12-21 19:00', 'pending', ['unit_id' => null])))->toBe('23514');
    });

    it('refuses the booking of a period blocked by the syndic as SLOT_TAKEN', function () {
        app(ReservationBookingService::class)->block($this->area, lifeAt('2026-12-21 08:00'), lifeAt('2026-12-21 20:00'), $this->syndic->id, 'Pintura');

        try {
            app(ReservationBookingService::class)->book($this->area, $this->unit->id, $this->resident->id, lifeAt('2026-12-21 18:00'), lifeAt('2026-12-21 23:00'));
            $this->fail('Booked a blocked period.');
        } catch (BookingRuleViolation $violation) {
            expect($violation->reason)->toBe(BookingRuleViolation::SLOT_TAKEN);
        }
    });
});

describe('decision of the syndic', function () {
    it('requires a reason to deny and records who decided, when and why', function () {
        $reservation = lifeReservation('2026-12-21 18:00', '2026-12-21 23:00');
        $uri = "/api/v1/reservations/{$reservation->id}";

        $this->client->patchJson($uri, ['status' => 'denied'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this->client->patchJson($uri, ['status' => 'denied', 'reason' => '   '])
            ->assertUnprocessable();

        $this->client->patchJson($uri, ['status' => 'denied', 'reason' => 'Salão em reforma'])
            ->assertOk()
            ->assertJsonPath('data.status', 'denied')
            ->assertJsonPath('data.decision_reason', 'Salão em reforma')
            ->assertJsonPath('data.decided_by', $this->syndic->id);

        expect($reservation->fresh()->decided_at->equalTo(now()))->toBeTrue();
    });

    it('records the confirmation, with an optional note', function () {
        $reservation = lifeReservation('2026-12-21 18:00', '2026-12-21 23:00');

        $this->client->patchJson("/api/v1/reservations/{$reservation->id}", ['status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.decided_by', $this->syndic->id)
            ->assertJsonPath('data.decision_reason', null);
    });

    it('records a cancellation apart from the decision', function () {
        $reservation = lifeReservation('2026-12-21 18:00', '2026-12-21 23:00', 'confirmed', [
            'decided_by' => $this->syndic->id,
            'decided_at' => now()->subDay(),
        ]);

        $this->client->patchJson("/api/v1/reservations/{$reservation->id}", ['status' => 'canceled', 'reason' => 'Vazamento'])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.cancel_reason', 'Vazamento')
            ->assertJsonPath('data.canceled_by', $this->syndic->id)
            ->assertJsonPath('data.decided_by', $this->syndic->id);
    });

    it('refuses transitions out of the lifecycle and statuses only the scheduler sets', function () {
        $expired = lifeReservation('2026-12-21 18:00', '2026-12-21 23:00', 'expired');
        $pending = lifeReservation('2026-12-22 18:00', '2026-12-22 23:00');

        $this->client->patchJson("/api/v1/reservations/{$expired->id}", ['status' => 'confirmed'])
            ->assertUnprocessable();
        $this->client->patchJson("/api/v1/reservations/{$pending->id}", ['status' => 'completed'])
            ->assertUnprocessable();
        $this->client->patchJson("/api/v1/reservations/{$pending->id}", ['status' => 'expired'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        expect($expired->fresh()->status)->toBe('expired')
            ->and($pending->fresh()->status)->toBe('pending');
    });
});

describe('block of the area', function () {
    it('blocks a period without unit or resident and takes it out of the availability', function () {
        $this->client->postJson("/api/v1/common-areas/{$this->area->id}/blocks", [
            'start_time' => '2026-12-21T00:00:00',
            'end_time' => '2026-12-22T00:00:00',
            'reason' => 'Manutenção elétrica',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'blocked')
            ->assertJsonPath('data.unit_id', null)
            ->assertJsonPath('data.unit', null)
            ->assertJsonPath('data.user', null)
            ->assertJsonPath('data.decision_reason', 'Manutenção elétrica')
            ->assertJsonPath('data.decided_by', $this->syndic->id)
            ->assertJsonPath('data.start_time', '2026-12-21T03:00:00.000000Z');

        $this->client->getJson("/api/v1/common-areas/{$this->area->id}/availability?from=2026-12-20&to=2026-12-22")
            ->assertOk()
            ->assertJsonPath('data.*.date', ['2026-12-20', '2026-12-22']);

        $this->client->getJson('/api/v1/reservations?status=blocked')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.counts.blocked', 1);
    });

    it('refuses to block over reservations and names them', function () {
        $reservation = lifeReservation('2026-12-21 18:00', '2026-12-21 23:00');

        $this->client->postJson("/api/v1/common-areas/{$this->area->id}/blocks", [
            'start_time' => '2026-12-21T08:00:00-03:00',
            'end_time' => '2026-12-21T20:00:00-03:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'SLOT_TAKEN')
            ->assertJsonPath('message', "Há reservas nesse período ({$reservation->protocol}). Recuse ou cancele antes de bloquear.");

        expect(Reservation::where('status', 'blocked')->exists())->toBeFalse();
    });

    it('lifts a block by canceling it, freeing the period', function () {
        $block = app(ReservationBookingService::class)->block($this->area, lifeAt('2026-12-21 08:00'), lifeAt('2026-12-21 23:00'), $this->syndic->id);

        $this->client->patchJson("/api/v1/reservations/{$block->id}", ['status' => 'canceled'])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled');

        expect(app(ReservationBookingService::class)->availability($this->area, '2026-12-21', '2026-12-21'))->toHaveKey('2026-12-21');
    });

    it('validates the period', function () {
        $uri = "/api/v1/common-areas/{$this->area->id}/blocks";

        $this->client->postJson($uri, ['start_time' => '2026-12-21T10:00:00-03:00', 'end_time' => '2026-12-21T09:00:00-03:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
        $this->client->postJson($uri, ['start_time' => '2026-12-18T10:00:00-03:00', 'end_time' => '2026-12-18T12:00:00-03:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    });

    it('reads a time without offset in the condominium zone when checking it ends in the future', function () {
        $uri = "/api/v1/common-areas/{$this->area->id}/blocks";

        // 12:00 in Sao Paulo is still ahead of 10:00 there, though behind 13:00 UTC.
        $this->client->postJson($uri, ['start_time' => '2026-12-19T11:00:00', 'end_time' => '2026-12-19T12:00:00'])
            ->assertCreated();
        $this->client->postJson($uri, ['start_time' => '2026-12-19T08:00:00', 'end_time' => '2026-12-19T09:00:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    });

    it('is for the syndic only', function () {
        $admin = User::factory()->create();
        Membership::factory()->role(EnumRoleUser::COMPANY_ADMIN)->create(['user_id' => $admin->id, 'condominium_id' => $this->condo->id]);

        actingAsJwt($admin, ['X-Condo-Id' => $this->condo->id])
            ->postJson("/api/v1/common-areas/{$this->area->id}/blocks", [
                'start_time' => '2026-12-21T08:00:00-03:00',
                'end_time' => '2026-12-21T20:00:00-03:00',
            ])
            ->assertForbidden();
    });
});

describe('cancellation by the resident', function () {
    it('cancels a pending reservation and frees the period', function () {
        $reservation = lifeReservation('2026-12-20 18:00', '2026-12-20 23:00');

        $this->lifecycle->cancelByResident($reservation, $this->resident);

        expect($reservation->fresh())
            ->status->toBe('canceled')
            ->canceled_by->toBe($this->resident->id)
            ->and(app(ReservationBookingService::class)->availability($this->area, '2026-12-20', '2026-12-20'))->toHaveKey('2026-12-20');
    });

    it('cancels a confirmed reservation only until cancel_until_hours before it starts', function (?int $hours, string $start, ?string $refusal) {
        $this->area->update(['booking_rules' => [...$this->area->booking_rules, 'cancel_until_hours' => $hours]]);
        $reservation = lifeReservation($start, CarbonImmutable::parse($start)->addHours(4)->format('Y-m-d H:i'), 'confirmed');

        try {
            $this->lifecycle->cancelByResident($reservation, $this->resident);
            $outcome = null;
        } catch (BookingRuleViolation $violation) {
            $outcome = $violation->reason;
        }

        expect($outcome)->toBe($refusal)
            ->and($reservation->fresh()->status)->toBe($refusal ? 'confirmed' : 'canceled');
    })->with([
        'default 48h, 3 days ahead' => [null, '2026-12-22 13:00', null],
        'default 48h, 47h ahead' => [null, '2026-12-21 09:00', 'CANCEL_TOO_LATE'],
        '12h, 13h ahead' => [12, '2026-12-19 23:00', null],
        '12h, 11h ahead' => [12, '2026-12-19 21:00', 'CANCEL_TOO_LATE'],
    ]);

    it('does not cancel what is not the resident\'s or no longer active', function (string $status, bool $own) {
        $reservation = lifeReservation('2026-12-25 18:00', '2026-12-25 23:00', $status);

        try {
            $this->lifecycle->cancelByResident($reservation, $own ? $this->resident : User::factory()->create());
            $this->fail('Canceled.');
        } catch (BookingRuleViolation $violation) {
            expect($violation->reason)->toBe(BookingRuleViolation::NOT_CANCELABLE);
        }
    })->with([
        'someone else\'s' => ['pending', false],
        'denied' => ['denied', true],
        'expired' => ['expired', true],
        'canceled' => ['canceled', true],
    ]);
});

describe('scheduler', function () {
    it('expires a pending reservation 48h after the request or when it starts, whichever comes first', function () {
        $old = lifeReservation('2026-12-28 18:00', '2026-12-28 23:00', extra: ['created_at' => now()->subHours(48)]);
        $recent = lifeReservation('2026-12-29 18:00', '2026-12-29 23:00', extra: ['created_at' => now()->subHours(47)]);
        $started = lifeReservation('2026-12-19 08:00', '2026-12-19 12:00', extra: ['created_at' => now()->subHours(3)]);
        $confirmed = lifeReservation('2026-12-27 18:00', '2026-12-27 23:00', 'confirmed', ['created_at' => now()->subDays(5)]);

        $this->artisan('reservations:expire-pending')
            ->expectsOutput('2 reservation(s) expired.')
            ->assertSuccessful();

        expect($old->fresh()->status)->toBe('expired')
            ->and($started->fresh()->status)->toBe('expired')
            ->and($recent->fresh()->status)->toBe('pending')
            ->and($confirmed->fresh()->status)->toBe('confirmed')
            ->and($old->fresh()->decided_at)->toBeNull();
    });

    it('takes the expiry hours from the config', function () {
        config(['reservations.pending_expires_after_hours' => 6]);
        $reservation = lifeReservation('2026-12-28 18:00', '2026-12-28 23:00', extra: ['created_at' => now()->subHours(7)]);

        $this->artisan('reservations:expire-pending')->assertSuccessful();

        expect($reservation->fresh()->status)->toBe('expired');
    });

    it('frees the period of an expired request for a new booking', function () {
        lifeReservation('2026-12-21 18:00', '2026-12-21 23:00', extra: ['created_at' => now()->subHours(49)]);

        $this->artisan('reservations:expire-pending')->assertSuccessful();

        $reservation = app(ReservationBookingService::class)->book($this->area, $this->unit->id, $this->resident->id, lifeAt('2026-12-21 18:00'), lifeAt('2026-12-21 23:00'));
        expect($reservation->status)->toBe('pending');
    });

    it('completes confirmed reservations whose period is over, and nothing else', function () {
        $over = lifeReservation('2026-12-18 18:00', '2026-12-18 23:00', 'confirmed');
        $endsNow = lifeReservation('2026-12-19 06:00', '2026-12-19 10:00', 'confirmed');
        $ongoing = lifeReservation('2026-12-19 08:00', '2026-12-19 12:00', 'confirmed', ['common_area_id' => CommonArea::factory()->create(['condominium_id' => $this->condo->id])->id]);
        $canceled = lifeReservation('2026-12-17 18:00', '2026-12-17 23:00', 'canceled');

        $this->artisan('reservations:complete')
            ->expectsOutput('2 reservation(s) completed.')
            ->assertSuccessful();

        expect($over->fresh()->status)->toBe('completed')
            ->and($endsNow->fresh()->status)->toBe('completed')
            ->and($ongoing->fresh()->status)->toBe('confirmed')
            ->and($canceled->fresh()->status)->toBe('canceled');
    });

    it('skips a reservation the syndic decided after it was selected', function () {
        $reservation = lifeReservation('2026-12-28 18:00', '2026-12-28 23:00', extra: ['created_at' => now()->subHours(50)]);
        $selected = $this->lifecycle->overduePending()->first();
        $this->lifecycle->transition($reservation, ReservationStatus::CONFIRMED, $this->syndic);

        expect(fn () => $this->lifecycle->transition($selected, ReservationStatus::EXPIRED))
            ->toThrow(Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException::class)
            ->and($reservation->fresh()->status)->toBe('confirmed');
    });

    it('runs both commands on the scheduler', function () {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event) => $event->command)->implode("\n");

        expect($commands)->toContain('reservations:expire-pending')
            ->toContain('reservations:complete');
    });
});
