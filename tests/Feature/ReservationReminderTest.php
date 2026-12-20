<?php

use App\Enums\MessageStatus;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use Carbon\CarbonImmutable;

/*
| #89: reminder of a confirmed reservation on the day before, on WhatsApp.
| The scheduler runs reservations:remind every hour; a reservation starting
| between 20h and 28h ahead is reminded once, between 08:00 and 21:00 in
| the condominium's zone. Fictitious numbers only.
*/

const REMIND_SP = 'America/Sao_Paulo';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 14:00', REMIND_SP));
    $this->whatsapp = fakeWhatsApp();
    $this->condo = remindCondo(REMIND_SP, 'condo-inst');
    $this->area = CommonArea::factory()->create([
        'condominium_id' => $this->condo->id,
        'name' => 'Salão de Festas',
        'booking_rules' => ['cancel_until_hours' => 24],
    ]);
    $this->resident = remindResident($this->condo, '+5541999990001');
});

function remindCondo(string $timezone, string $instance): Condominium
{
    $condo = Condominium::factory()->create(['timezone' => $timezone]);
    WhatsappInstance::create([
        'condominium_id' => $condo->id,
        'instance_id' => $instance,
        'instance_token' => 'token',
        'status' => 'connected',
    ]);

    return $condo;
}

function remindResident(Condominium $condo, string $phone, bool $active = true): User
{
    $user = User::factory()->create(['phone_number' => $phone, 'wa_jid' => null]);
    Membership::factory()->create([
        'user_id' => $user->id,
        'condominium_id' => $condo->id,
        'unit_id' => Unit::factory()->create(['condominium_id' => $condo->id])->id,
        'is_active' => $active,
    ]);

    return $user;
}

/** A reservation of 5 hours starting at $start (local time of the condominium). */
function remindReservation(string $start, string $status = 'confirmed', array $extra = []): Reservation
{
    $timezone = ($extra['condo'] ?? test()->condo)->timezone;
    $begin = CarbonImmutable::parse($start, $timezone);

    return Reservation::factory()->create([
        'condominium_id' => ($extra['condo'] ?? test()->condo)->id,
        'common_area_id' => ($extra['area'] ?? test()->area)->id,
        'user_id' => array_key_exists('user', $extra) ? $extra['user']?->id : test()->resident->id,
        'start_time' => $begin,
        'end_time' => $begin->addHours(5),
        'status' => $status,
    ]);
}

function remind(): void
{
    test()->artisan('reservations:remind')->assertSuccessful();
}

describe('the window', function () {
    test('a reservation starting in 28h is reminded, with the area cancellation rule', function () {
        $reservation = remindReservation('2026-12-20 18:00');

        remind();

        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->sent[0]['to'])->toBe('5541999990001')
            ->and($this->whatsapp->sent[0]['instance'])->toBe('condo-inst')
            ->and($this->whatsapp->lastText())->toBe(implode("\n", [
                "*Lembrete: {$reservation->fresh()->protocol}* — Salão de Festas",
                'Amanhã (20/12), 18:00–23:00.',
                'Se não puder ir, cancele até 19/12 às 18:00: envie *menu* e escolha *Meus Pedidos*.',
            ]))
            ->and($reservation->fresh()->reminder_sent_at)->not->toBeNull();

        // Through the reliable sending: logged, not tied to the reservation
        // (that row is the notice of its status, #16).
        $log = MessageLog::sole();
        expect($log->status)->toBe(MessageStatus::SENT)
            ->and($log->reservation_id)->toBeNull()
            ->and($log->user_id)->toBe($this->resident->id);
    });

    test('a reservation further than 28h or closer than 20h is not reminded', function () {
        $far = remindReservation('2026-12-20 18:01');
        $near = remindReservation('2026-12-20 09:59');

        remind();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and($far->fresh()->reminder_sent_at)->toBeNull()
            ->and($near->fresh()->reminder_sent_at)->toBeNull();
    });

    test('the window is read in the condominium zone', function () {
        // 21:30 in Sao Paulo (quiet), 20:30 in Manaus (sending hours).
        $this->travelTo(CarbonImmutable::parse('2026-12-19 21:30', REMIND_SP));
        $manaus = remindCondo('America/Manaus', 'manaus-inst');
        $area = CommonArea::factory()->create(['condominium_id' => $manaus->id, 'name' => 'Churrasqueira', 'booking_rules' => ['cancel_until_hours' => 0]]);
        $neighbor = remindResident($manaus, '+5592999990002');

        remindReservation('2026-12-20 18:00', extra: ['condo' => $manaus, 'area' => $area, 'user' => $neighbor]);
        $here = remindReservation('2026-12-20 20:00');

        remind();

        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->sent[0]['to'])->toBe('5592999990002')
            ->and($this->whatsapp->lastText())
            ->toContain('Churrasqueira')
            ->toContain('Amanhã (20/12), 18:00–23:00.')
            ->toContain('cancele antes do início')
            ->and($here->fresh()->reminder_sent_at)->toBeNull();
    });
    test('the edges of the window are included', function () {
        $near = remindReservation('2026-12-20 10:00'); // exactly 20h ahead
        $far = remindReservation('2026-12-20 18:00'); // exactly 28h ahead

        remind();

        expect($this->whatsapp->sent)->toHaveCount(2)
            ->and($near->fresh()->reminder_sent_at)->not->toBeNull()
            ->and($far->fresh()->reminder_sent_at)->not->toBeNull();
    });

    test('two condominiums due in the same run: each through its own instance, to its own resident', function () {
        $other = remindCondo(REMIND_SP, 'other-inst');
        $area = CommonArea::factory()->create(['condominium_id' => $other->id, 'name' => 'Churrasqueira', 'booking_rules' => ['cancel_until_hours' => 24]]);
        $neighbor = remindResident($other, '+5541999990005');

        remindReservation('2026-12-20 18:00');
        remindReservation('2026-12-20 17:00', extra: ['condo' => $other, 'area' => $area, 'user' => $neighbor]);

        remind();

        $sent = collect($this->whatsapp->sent)->keyBy('instance');
        expect($sent)->toHaveCount(2)
            ->and($sent['condo-inst']['to'])->toBe('5541999990001')
            ->and($sent['other-inst']['to'])->toBe('5541999990005')
            ->and(MessageLog::where('condominium_id', $this->condo->id)->sole()->user_id)->toBe($this->resident->id)
            ->and(MessageLog::where('condominium_id', $other->id)->sole()->user_id)->toBe($neighbor->id);
    });
});

describe('the cancellation rule', function () {
    test('past the deadline of the area, cancelling is not offered', function () {
        $this->area->update(['booking_rules' => []]); // default: 48h

        remindReservation('2026-12-20 18:00');

        remind();

        expect($this->whatsapp->lastText())
            ->toContain('O prazo para cancelar pelo WhatsApp (até 48h antes) já passou. Se não puder ir, avise o síndico.')
            ->not->toContain('Meus Pedidos');
    });

    test('a period that ends the next day shows the end date', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 20:00', REMIND_SP));
        remindReservation('2026-12-20 22:00');

        remind();

        expect($this->whatsapp->lastText())->toContain('Amanhã (20/12), 22:00–03:00 (21/12).');
    });
});

describe('once per reservation', function () {
    test('running twice reminds once', function () {
        remindReservation('2026-12-20 18:00');

        remind();
        $this->travelTo(CarbonImmutable::parse('2026-12-19 15:00', REMIND_SP));
        remind();

        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and(MessageLog::count())->toBe(1);
    });

    test('one already marked by another run is skipped', function () {
        $reservation = remindReservation('2026-12-20 18:00');
        $reservation->forceFill(['reminder_sent_at' => now()])->save();

        remind();

        expect($this->whatsapp->sent)->toBeEmpty();
    });
});

describe('quiet hours', function () {
    test('nothing is sent after 21:00 nor before 08:00', function () {
        $reservation = remindReservation('2026-12-20 20:00');

        $this->travelTo(CarbonImmutable::parse('2026-12-19 22:00', REMIND_SP));
        remind();
        $this->travelTo(CarbonImmutable::parse('2026-12-20 07:00', REMIND_SP));
        remind();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and($reservation->fresh()->reminder_sent_at)->toBeNull();
    });

    test('21:00 is still a sending hour, 21:01 is not', function () {
        $atNine = remindReservation('2026-12-20 18:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-19 21:00', REMIND_SP));
        remind();

        $afterNine = remindReservation('2026-12-20 23:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-19 21:01', REMIND_SP));
        remind();

        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($atNine->fresh()->reminder_sent_at)->not->toBeNull()
            ->and($afterNine->fresh()->reminder_sent_at)->toBeNull();
    });

    test('a window that fell in the night is caught at 08:00, while not started', function () {
        // Starts at 03:00 on 21/12: its window (23:00 on 19/12 to 07:00 on
        // 20/12) has no sending hour.
        $reservation = remindReservation('2026-12-21 03:00');
        $started = remindReservation('2026-12-20 07:00');

        $this->travelTo(CarbonImmutable::parse('2026-12-20 08:00', REMIND_SP));
        remind();

        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->lastText())->toContain('Amanhã (21/12), 03:00–08:00.')
            ->and($reservation->fresh()->reminder_sent_at)->not->toBeNull()
            ->and($started->fresh()->reminder_sent_at)->toBeNull();
    });

    test('later runs of the day keep the 20h lower bound', function () {
        $reservation = remindReservation('2026-12-21 03:00');

        $this->travelTo(CarbonImmutable::parse('2026-12-20 09:00', REMIND_SP));
        remind();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and($reservation->fresh()->reminder_sent_at)->toBeNull();
    });

    test('the morning catch-up says "hoje" for a reservation of the same day', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 08:00', REMIND_SP));
        remindReservation('2026-12-20 10:00');

        remind();

        expect($this->whatsapp->lastText())->toContain('Hoje (20/12), 10:00–15:00.');
    });
});

describe('who is not reminded', function () {
    test('canceled, pending and blocked reservations', function () {
        remindReservation('2026-12-20 18:00', 'canceled');
        remindReservation('2026-12-20 10:00', 'pending');
        remindReservation('2026-12-20 15:00', 'blocked', ['user' => null]);
        remindReservation('2026-12-20 16:00', 'completed');

        remind();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(Reservation::whereNotNull('reminder_sent_at')->count())->toBe(0);
    });

    test('a resident who was removed, or who left the condominium', function () {
        // users.phone_number is required and a confirmed reservation has a
        // user (reservations_unit_unless_block): no phone means no user.
        $removed = remindResident($this->condo, '+5541999990004');
        remindReservation('2026-12-20 18:00', extra: ['user' => $removed]);
        $removed->delete();
        remindReservation('2026-12-20 12:00', extra: ['user' => remindResident($this->condo, '+5541999990003', active: false)]);

        remind();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(MessageLog::count())->toBe(0);
    });

    test('a condominium without a WhatsApp instance: not marked, a later run may send', function () {
        WhatsappInstance::where('condominium_id', $this->condo->id)->delete();
        $reservation = remindReservation('2026-12-20 18:00');

        remind();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and($reservation->fresh()->reminder_sent_at)->toBeNull();
    });
});

test('the scheduler runs it every hour', function () {
    $event = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'reservations:remind'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(10)
        ->and($event->onOneServer)->toBeTrue();
});
