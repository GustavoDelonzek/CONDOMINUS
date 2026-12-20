<?php

use App\Enums\MessageStatus;
use App\Jobs\SendWhatsAppMessages;
use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Reservations\ReservationNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| The syndic is told on WhatsApp of a reservation waiting for approval
| (#84), like a new occurrence (#51). Clock frozen on Saturday 19/12/2026,
| 10:00 in the condominium's zone (Manaus, UTC-4): with the default rules
| the first free date is Monday 21/12, whole day 08:00–22:00.
|--------------------------------------------------------------------------
*/

const RS84_JID = '5541944443333@s.whatsapp.net';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Manaus'));
    $this->condo = Condominium::factory()->create(['timezone' => 'America/Manaus']);
    $block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco B']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $block->id, 'number' => '202']);
    $this->resident = User::factory()->create(['phone_number' => '+5541944443333']);
    Membership::factory()->resident()->create([
        'user_id' => $this->resident->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->syndic = User::factory()->create(['phone_number' => '+5541933332222']);
    Membership::factory()->syndic()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $this->condo->id,
    ]);
    $this->area = CommonArea::factory()->create([
        'condominium_id' => $this->condo->id,
        'name' => 'Salão de festas',
        'booking_rules' => ['requires_approval' => true],
    ]);
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token',
        'status' => 'connected',
    ]);
    $this->whatsapp = fakeWhatsApp();
});

/** Request the first area, first date and confirm, through the bot. */
function rs84Book(): void
{
    foreach (['oi', '2', '1', '1', '1'] as $text) {
        sendFromWhatsApp(RS84_JID, $text, test()->condo, test()->whatsapp);
    }
}

/** @return list<array{instance: string, to: string, text: string, id: string}> */
function rs84SentTo(string $to): array
{
    return array_values(array_filter(test()->whatsapp->sent, fn (array $sent) => $sent['to'] === $to));
}

it('tells the syndic of a pending reservation with protocol, area, local period and unit', function () {
    rs84Book();

    expect(Reservation::sole()->status)->toBe('pending');

    $toSyndic = rs84SentTo('5541933332222');

    expect($toSyndic)->toHaveCount(1)
        ->and($toSyndic[0]['instance'])->toBe('condo-inst')
        ->and($toSyndic[0]['text'])->toBe(
            "*Nova reserva para aprovar RS-1*\nEspaço: Salão de festas\nData: 21/12/2026, 08:00–22:00\n"
            ."Unidade: Bloco B - 202\n\nAprove ou recuse pelo painel."
        );

    $log = MessageLog::where('user_id', $this->syndic->id)->sole();
    expect($log)
        ->direction->toBe('outbound')
        ->status->toBe(MessageStatus::SENT)
        // Not the resident's notice of the reservation (#16).
        ->reservation_id->toBeNull()
        ->and(Reservation::sole()->latestNotification)->toBeNull();

    // The resident's own reply is unchanged.
    expect(collect(rs84SentTo('5541944443333'))->pluck('text')->implode("\n"))
        ->toContain('Reserva solicitada!')
        ->toContain('Aguarde a aprovação do síndico.');
});

it('shows the unit by its number when its block was removed', function () {
    $this->unit->block->delete();

    rs84Book();

    expect(rs84SentTo('5541933332222')[0]['text'])->toContain('Unidade: Unidade 202');
});

it('does not tell anyone of a reservation confirmed at once', function () {
    $this->area->update(['booking_rules' => ['requires_approval' => false]]);

    rs84Book();

    expect(Reservation::sole()->status)->toBe('confirmed')
        ->and(rs84SentTo('5541933332222'))->toBe([])
        ->and(MessageLog::where('user_id', $this->syndic->id)->exists())->toBeFalse();
});

it('tells every active syndic who wants it, and no one else', function () {
    $second = User::factory()->create(['phone_number' => '+5541911110000', 'wa_jid' => '5541911110000@s.whatsapp.net']);
    Membership::factory()->syndic()->create(['user_id' => $second->id, 'condominium_id' => $this->condo->id]);

    $optedOut = User::factory()->create(['phone_number' => '+5541900002222']);
    Membership::factory()->syndic()->create([
        'user_id' => $optedOut->id,
        'condominium_id' => $this->condo->id,
        'notify_new_occurrences' => false,
    ]);

    $inactive = User::factory()->create(['phone_number' => '+5541900003333']);
    Membership::factory()->syndic()->inactive()->create(['user_id' => $inactive->id, 'condominium_id' => $this->condo->id]);

    $elsewhere = User::factory()->create(['phone_number' => '+5541900004444']);
    Membership::factory()->syndic()->create(['user_id' => $elsewhere->id]);

    rs84Book();

    $told = MessageLog::where('direction', 'outbound')
        ->where('user_id', '!=', $this->resident->id)
        ->pluck('user_id')
        ->sort()
        ->values()
        ->all();

    expect($told)->toBe(collect([$this->syndic->id, $second->id])->sort()->values()->all())
        ->and(rs84SentTo('5541911110000@s.whatsapp.net'))->toHaveCount(1);
});

it('does not tell a syndic of their own request', function () {
    Membership::factory()->syndic()->create([
        'user_id' => $this->resident->id,
        'condominium_id' => $this->condo->id,
    ]);

    rs84Book();

    expect(collect(rs84SentTo('5541944443333'))->pluck('text')->implode("\n"))
        ->not->toContain('Nova reserva para aprovar')
        ->and(rs84SentTo('5541933332222'))->toHaveCount(1);
});

it('registers the reservation and logs it when there is no syndic to tell', function () {
    Membership::where('role', 'syndic')->update(['notify_new_occurrences' => false]);
    Log::spy();

    rs84Book();

    expect(Reservation::sole()->status)->toBe('pending')
        ->and(rs84SentTo('5541933332222'))->toBe([]);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'No syndic to tell of a pending reservation'))->once();
});

it('queues the message on the notifications queue, after the commit', function () {
    Queue::fake();

    rs84Book();

    Queue::assertPushedOn('notifications', SendWhatsAppMessages::class, fn (SendWhatsAppMessages $job) => $job->messages[0]->to === '5541933332222'
        && str_contains($job->messages[0]->text, 'RS-1')
        && $job->afterCommit === true);
});

it('does not tell the syndic of a reservation made in the panel nor of a block', function () {
    $client = actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id]);

    $client->postJson('/api/v1/reservations', [
        'common_area_id' => $this->area->id,
        'unit_id' => $this->unit->id,
        'start_time' => '2026-12-22 08:00',
        'end_time' => '2026-12-22 22:00',
    ])->assertSuccessful();

    $client->postJson("/api/v1/common-areas/{$this->area->id}/blocks", [
        'start_time' => '2026-12-23 08:00',
        'end_time' => '2026-12-23 22:00',
        'reason' => 'Manutenção',
    ])->assertSuccessful();

    expect(Reservation::pluck('status')->sort()->values()->all())->toBe(['blocked', 'confirmed'])
        ->and(rs84SentTo('5541933332222'))->toBe([])
        ->and(MessageLog::where('user_id', $this->syndic->id)->exists())->toBeFalse();
});

it('registers the reservation and logs it when the condominium has no WhatsApp instance', function () {
    Log::spy();
    $notifier = app(ReservationNotifier::class);
    $reservation = Reservation::factory()->create([
        'condominium_id' => $this->condo->id,
        'common_area_id' => $this->area->id,
        'unit_id' => $this->unit->id,
        'user_id' => $this->resident->id,
    ]);
    WhatsappInstance::where('condominium_id', $this->condo->id)->delete();

    expect($notifier->pendingToSyndics($reservation))->toBe(0)
        ->and($reservation->fresh()->status)->toBe('pending')
        ->and(MessageLog::where('user_id', $this->syndic->id)->exists())->toBeFalse();
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'condominium has no WhatsApp instance'))->once();
});

it('shows the end date in the syndic text when the period ends on another local day', function () {
    $reservation = Reservation::factory()->create([
        'condominium_id' => $this->condo->id,
        'common_area_id' => $this->area->id,
        'unit_id' => $this->unit->id,
        'user_id' => $this->resident->id,
        'start_time' => CarbonImmutable::parse('2026-12-26 20:00', 'America/Manaus'),
        'end_time' => CarbonImmutable::parse('2026-12-27 02:00', 'America/Manaus'),
    ]);

    expect(app(ReservationNotifier::class)->syndicText($reservation))
        ->toContain('Data: 26/12/2026, 20:00–27/12/2026, 02:00');
});
