<?php

use App\Enums\MessageStatus;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\MessageLog;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Reservations\ReservationLifecycleService;
use App\Services\Reservations\ReservationNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

/*
| #16 (reservations): the resident is told, by default, when the syndic
| approves, denies or cancels their reservation and when it expires. The
| notice is the message_logs row tied to the reservation (no timeline).
| Clock frozen at 10:00 on Saturday 19/12/2026 in Sao Paulo.
*/

const NOTE_SP = 'America/Sao_Paulo';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', NOTE_SP));
    $this->whatsapp = fakeWhatsApp();
    $this->condo = Condominium::factory()->create(['timezone' => NOTE_SP]);
    $this->syndic = User::factory()->create();
    $this->client = actingAsSyndic($this->condo, $this->syndic);
    $this->area = CommonArea::factory()->create([
        'condominium_id' => $this->condo->id,
        'name' => 'Salão de Festas',
        'booking_rules' => ['cancel_until_hours' => 24],
    ]);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->resident = User::factory()->create(['phone_number' => '+5541999998888', 'wa_jid' => null]);
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token',
        'status' => 'connected',
    ]);
    $this->reservation = noteReservation();
});

/** The resident's reservation for 27/12, 18:00–23:00 local time. */
function noteReservation(string $status = 'pending', array $extra = []): Reservation
{
    return Reservation::factory()->create([
        'condominium_id' => test()->condo->id,
        'common_area_id' => test()->area->id,
        'unit_id' => test()->unit->id,
        'user_id' => test()->resident->id,
        'start_time' => CarbonImmutable::parse('2026-12-27 18:00', NOTE_SP),
        'end_time' => CarbonImmutable::parse('2026-12-27 23:00', NOTE_SP),
        'status' => $status,
        ...$extra,
    ]);
}

function notePatch(array $payload, ?Reservation $reservation = null): Illuminate\Testing\TestResponse
{
    return test()->client->patchJson('/api/v1/reservations/'.($reservation ?? test()->reservation)->id, $payload);
}

describe('what notifies', function () {
    test('an approval tells the resident, in the condominium zone', function () {
        notePatch(['status' => 'confirmed'])->assertOk();

        $protocol = $this->reservation->fresh()->protocol;
        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->sent[0]['to'])->toBe('5541999998888')
            ->and($this->whatsapp->lastText())->toBe(implode("\n", [
                "*Reserva {$protocol}* — Salão de Festas",
                'Data: 27/12/2026, 18:00–23:00',
                'Status: *Confirmada*',
                'Cancelamento: até 24h antes do início.',
            ]));
    });

    test('a denial carries the reason', function () {
        notePatch(['status' => 'denied', 'reason' => 'Salão em manutenção.'])->assertOk();

        expect($this->whatsapp->lastText())
            ->toContain($this->reservation->fresh()->protocol)
            ->toContain('Status: *Recusada*')
            ->toContain('Motivo: "Salão em manutenção."');
    });

    test('a cancellation by the syndic says so, with the reason when given', function () {
        $confirmed = noteReservation('confirmed', [
            'start_time' => CarbonImmutable::parse('2026-12-28 18:00', NOTE_SP),
            'end_time' => CarbonImmutable::parse('2026-12-28 23:00', NOTE_SP),
        ]);

        notePatch(['status' => 'canceled', 'reason' => 'Obra no prédio.'], $confirmed)->assertOk();
        notePatch(['status' => 'canceled'])->assertOk();

        [$withReason, $without] = $this->whatsapp->texts();
        expect($withReason)->toContain('Status: *Cancelada* pelo síndico')
            ->toContain('Motivo: "Obra no prédio."')
            ->and($without)->toContain('Status: *Cancelada* pelo síndico')
            ->not->toContain('Motivo');
    });

    test('an expiry by the scheduler tells the resident', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-27 18:00', NOTE_SP));

        $this->artisan('reservations:expire-pending')->assertSuccessful();

        expect($this->reservation->fresh()->status)->toBe('expired')
            ->and($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->lastText())
            ->toContain($this->reservation->fresh()->protocol)
            ->toContain('Status: *Expirada*')
            ->toContain('não foi analisado a tempo')
            // The period has started: no point in asking again.
            ->not->toContain('faça um novo pedido');
    });

    test('an expiry before the start invites a new request', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', NOTE_SP)
            ->addHours((int) config('reservations.pending_expires_after_hours')));

        $this->artisan('reservations:expire-pending')->assertSuccessful();

        expect($this->reservation->fresh()->status)->toBe('expired')
            ->and($this->whatsapp->lastText())->toContain('Se ainda quiser a área, faça um novo pedido.');
    });

    test('marking it completed tells no one', function () {
        $confirmed = noteReservation('confirmed', [
            'start_time' => CarbonImmutable::parse('2026-12-18 18:00', NOTE_SP),
            'end_time' => CarbonImmutable::parse('2026-12-18 23:00', NOTE_SP),
        ]);

        notePatch(['status' => 'completed'], $confirmed)->assertOk();
        $this->artisan('reservations:complete')->assertSuccessful();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(MessageLog::count())->toBe(0);
    });

    test('the resident cancelling it themselves is not told again', function () {
        app(ReservationLifecycleService::class)->cancelByResident($this->reservation, $this->resident);

        expect($this->whatsapp->sent)->toBeEmpty();
    });

    test('lifting a block tells no one', function () {
        $block = $this->client->postJson("/api/v1/common-areas/{$this->area->id}/blocks", [
            'start_time' => '2026-12-29 08:00',
            'end_time' => '2026-12-29 18:00',
            'reason' => 'Dedetização',
        ])->assertCreated()->json('data.id');

        notePatch(['status' => 'canceled'], Reservation::find($block))->assertOk();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(MessageLog::count())->toBe(0);
    });

    test('the panel can opt out per change', function () {
        notePatch(['status' => 'confirmed', 'notify_resident' => false])->assertOk();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(MessageLog::count())->toBe(0);
    });

    test('a null notify_resident is rejected', function () {
        notePatch(['status' => 'confirmed', 'notify_resident' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('notify_resident');

        expect($this->reservation->fresh()->status)->toBe('pending');
    });
});

describe('outcome in message_logs', function () {
    test('a delivered notice is logged as sent and tied to the reservation', function () {
        notePatch(['status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('data.resident_notification.status', 'sent')
            ->assertJsonPath('data.resident_notification.reason', null);

        $log = MessageLog::sole();
        expect($log->reservation_id)->toBe($this->reservation->id)
            ->and($log->status)->toBe(MessageStatus::SENT)
            ->and($log->user_id)->toBe($this->resident->id)
            ->and($this->reservation->notifications()->count())->toBe(1);
    });

    test('the listing shows the last notice', function () {
        $other = noteReservation('pending', [
            'start_time' => CarbonImmutable::parse('2026-12-30 18:00', NOTE_SP),
            'end_time' => CarbonImmutable::parse('2026-12-30 23:00', NOTE_SP),
        ]);
        notePatch(['status' => 'confirmed'])->assertOk();
        $this->travel(1)->minutes();
        // The second notice fails, so the listing must pick the newer one.
        $this->whatsapp->failNext(1, new RequestException(new Response(new GuzzleHttp\Psr7\Response(400))));
        notePatch(['status' => 'canceled', 'reason' => 'Obra.'])->assertOk();

        $rows = collect($this->client->getJson('/api/v1/reservations')->assertOk()->json('data'))->keyBy('id');

        expect(MessageLog::where('reservation_id', $this->reservation->id)->oldest()->value('status'))->toBe(MessageStatus::SENT)
            ->and($rows[$this->reservation->id]['resident_notification']['status'])->toBe('failed')
            ->and($rows[$this->reservation->id]['resident_notification']['reason'])->toBe('send_failed')
            ->and($rows[$other->id]['resident_notification'])->toBeNull();
    });

    test('without a WhatsApp instance it is logged as failed, with a code and not the raw error', function () {
        WhatsappInstance::query()->delete();

        notePatch(['status' => 'denied', 'reason' => 'Lotado.'])
            ->assertOk()
            ->assertJsonPath('data.resident_notification.status', 'failed')
            ->assertJsonPath('data.resident_notification.reason', 'no_instance')
            ->assertJsonMissingPath('data.resident_notification.error');

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(MessageLog::sole()->status)->toBe(MessageStatus::FAILED);
    });

    test('a send that fails is logged as failed and the decision stands', function () {
        $this->whatsapp->failNext(1, new RequestException(new Response(new GuzzleHttp\Psr7\Response(400))));

        notePatch(['status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.resident_notification.status', 'failed')
            ->assertJsonPath('data.resident_notification.reason', 'send_failed');

        expect(MessageLog::sole()->status)->toBe(MessageStatus::FAILED);
    });

    test('without a resident to write to it is skipped and the decision stands', function () {
        $this->resident->delete();

        notePatch(['status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.resident_notification', null);

        expect($this->whatsapp->sent)->toBeEmpty();
    });

    test('the date follows the condominium zone, not the app zone', function () {
        $this->condo->update(['timezone' => 'America/Manaus']);

        $text = app(ReservationNotifier::class)->text($this->reservation->fresh());

        // 18:00 in Sao Paulo is 17:00 in Manaus.
        expect($text)->toContain('Data: 27/12/2026, 17:00–22:00');
    });

    test('a period past midnight shows the end date', function () {
        $late = noteReservation('confirmed', [
            'start_time' => CarbonImmutable::parse('2026-12-29 22:00', NOTE_SP),
            'end_time' => CarbonImmutable::parse('2026-12-30 02:00', NOTE_SP),
        ]);

        expect(app(ReservationNotifier::class)->text($late))
            ->toContain('Data: 29/12/2026, 22:00–30/12/2026, 02:00');
    });
});
