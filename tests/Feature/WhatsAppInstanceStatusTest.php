<?php

use App\Models\Condominium;
use App\Models\WhatsappInstance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;

/*
| GET /v1/whatsapp/instance (FRONT #22, #47): the real state as the provider
| tells it now, never an optimistic "open", and the bot's number masked
| while it is connected. Only fields were added to the original contract.
*/

beforeEach(function () {
    $this->now = CarbonImmutable::parse('2026-12-20 15:00:00', 'UTC');
    $this->travelTo($this->now);
    Mail::fake();
    $this->whatsapp = fakeWhatsApp();
    $this->condo = Condominium::factory()->create();
});

function statusInstance(array $attributes = []): WhatsappInstance
{
    return WhatsappInstance::create([
        'condominium_id' => test()->condo->id,
        'instance_id' => 'condo-status',
        'instance_token' => 'token-ficticio',
        'status' => 'open',
        ...$attributes,
    ]);
}

it('has the new fields empty when nothing is configured', function () {
    actingAsSyndic($this->condo)->getJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJson([
            'status' => 'not_configured',
            'phone_number_connected' => null,
            'state' => null,
            'state_live' => false,
            'state_checked_at' => null,
            'phone_number_masked' => null,
        ]);
});

it('gives the connected number masked while the provider says open', function () {
    statusInstance();
    $this->whatsapp->connectionState = 'open';
    $this->whatsapp->connectedJid = '554291239043@s.whatsapp.net';

    actingAsSyndic($this->condo)->getJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJsonPath('status', 'open')
        ->assertJsonPath('state', 'open')
        ->assertJsonPath('state_live', true)
        ->assertJsonPath('state_checked_at', $this->now->toJSON())
        // Ninth digit put back, then masked.
        ->assertJsonPath('phone_number_masked', '+55 42 9****-9043')
        ->assertJsonPath('phone_number_connected', '+5542991239043');

    expect(WhatsappInstance::sole()->phone_number_connected)->toBe('+5542991239043');
});

it('shows the real state when the stored one was open', function (string $state) {
    statusInstance(['phone_number_connected' => '+5542991239043']);
    $this->whatsapp->connectionState = $state;
    $this->whatsapp->connectedJid = '5542991239043@s.whatsapp.net';

    actingAsSyndic($this->condo)->getJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJsonPath('status', $state)
        ->assertJsonPath('state', $state)
        ->assertJsonPath('state_live', true)
        ->assertJsonPath('phone_number_masked', null);
})->with(['close', 'connecting']);

it('has no masked number when the provider does not tell it', function () {
    statusInstance(['phone_number_connected' => '+5542991239043']);
    $this->whatsapp->connectedJid = null;

    actingAsSyndic($this->condo)->getJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJsonPath('state', 'open')
        ->assertJsonPath('phone_number_masked', null);
});

it('has no masked number when the provider fails to tell it', function () {
    statusInstance();
    $this->whatsapp->connectedJid = '5542991239043@s.whatsapp.net';
    $this->whatsapp->connectedJidFailure = new RuntimeException('Evolution down');

    actingAsSyndic($this->condo)->getJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJsonPath('state', 'open')
        ->assertJsonPath('state_live', true)
        ->assertJsonPath('phone_number_masked', null);
});

it('marks the last known state as not live when the provider is down', function () {
    $checkedAt = $this->now->subMinutes(10);
    statusInstance(['status_checked_at' => $checkedAt]);
    $this->whatsapp->connectionStateFailure = new RuntimeException('Evolution down');
    $this->whatsapp->connectedJid = '5542991239043@s.whatsapp.net';

    actingAsSyndic($this->condo)->getJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJsonPath('status', 'open')
        ->assertJsonPath('state', 'open')
        ->assertJsonPath('state_live', false)
        ->assertJsonPath('state_checked_at', $checkedAt->toJSON())
        ->assertJsonPath('phone_number_masked', null);
});

it('reads an unknown stored state as close', function () {
    statusInstance(['status' => 'qrcode']);
    $this->whatsapp->connectionStateFailure = new RuntimeException('Evolution down');

    actingAsSyndic($this->condo)->getJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJsonPath('status', 'qrcode')
        ->assertJsonPath('state', 'close');
});

it('gives nothing of another condominium instance', function () {
    statusInstance(['phone_number_connected' => '+5542991239043']);
    $this->whatsapp->connectionState = 'open';
    $this->whatsapp->connectedJid = '5542991239043@s.whatsapp.net';

    actingAsSyndic(Condominium::factory()->create())->getJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJsonPath('status', 'not_configured')
        ->assertJsonPath('phone_number_connected', null)
        ->assertJsonPath('phone_number_masked', null);
});
