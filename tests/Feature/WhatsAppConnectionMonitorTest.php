<?php

use App\Mail\WhatsAppDisconnected;
use App\Mail\WhatsAppReconnected;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\EvolutionApiProvider;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
| #47: monitoring of the WhatsApp connection. The CONNECTION_UPDATE webhook
| and the whatsapp:health command store the state; a connected instance
| that stays down for whatsapp.monitor.alert_after_minutes (5) gets one
| e-mail to the syndics per drop, and one when it is back. Never WhatsApp.
*/

beforeEach(function () {
    $this->now = CarbonImmutable::parse('2026-12-19 15:00:00', 'UTC');
    $this->travelTo($this->now);
    Mail::fake();
    $this->whatsapp = fakeWhatsApp();

    $this->condo = Condominium::factory()->create(['name' => 'Residencial Teste', 'timezone' => 'America/Sao_Paulo']);
    $this->instance = WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-monitor',
        'instance_token' => 'token-ficticio',
        'status' => 'open',
    ]);
    $this->secret = $this->instance->rotateWebhookSecret();

    $this->syndic = User::factory()->create(['email' => 'sindico@example.com']);
    Membership::factory()->syndic()->create(['user_id' => $this->syndic->id, 'condominium_id' => $this->condo->id]);
});

function connectionUpdate(string $state, string $instance = 'condo-monitor'): array
{
    return [
        'event' => 'connection.update',
        'instance' => $instance,
        'data' => ['instance' => $instance, 'state' => $state, 'statusReason' => $state === 'open' ? 200 : 401],
    ];
}

function postConnectionUpdate(string $state, ?string $secret = null)
{
    return test()->postJson('/api/v1/whatsapp/webhook/condo-monitor', connectionUpdate($state), [
        'X-Webhook-Secret' => $secret ?? test()->secret,
    ]);
}

describe('CONNECTION_UPDATE webhook', function () {
    it('records the state and when it was received', function () {
        postConnectionUpdate('close')->assertOk()->assertJsonPath('status', 'recorded');

        $instance = $this->instance->fresh();
        expect($instance->status)->toBe('close')
            ->and($instance->status_checked_at->equalTo($this->now))->toBeTrue()
            ->and($instance->disconnected_at->equalTo($this->now))->toBeTrue()
            ->and($instance->disconnect_alerted_at)->toBeNull();
    });

    it('is authenticated like any other event', function () {
        postConnectionUpdate('close', 'forjado')->assertUnauthorized();

        expect($this->instance->fresh()->status)->toBe('open');
    });

    it('ignores a connection event without a state', function () {
        $this->postJson('/api/v1/whatsapp/webhook/condo-monitor', [
            'event' => 'connection.update',
            'data' => ['instance' => 'condo-monitor'],
        ], ['X-Webhook-Secret' => $this->secret])->assertOk()->assertJsonPath('status', 'ignored');

        expect($this->instance->fresh()->status)->toBe('open');
    });

    it('does not alert a drop of a few seconds', function () {
        postConnectionUpdate('close');
        $this->travel(20)->seconds();
        postConnectionUpdate('connecting');
        $this->travel(10)->seconds();
        postConnectionUpdate('open');

        expect($this->instance->fresh()->disconnected_at)->toBeNull();
        Mail::assertNothingOutgoing();
    });

    it('stores only the known states', function () {
        postConnectionUpdate(' OPEN ')->assertOk();
        expect($this->instance->fresh()->status)->toBe('open');

        postConnectionUpdate(str_repeat('x', 300))->assertOk();
        expect($this->instance->fresh()->status)->toBe('close');
    });

    it('does not touch the instance of another condominium', function () {
        $other = WhatsappInstance::create([
            'condominium_id' => Condominium::factory()->create()->id,
            'instance_id' => 'condo-outro',
            'instance_token' => 'token-ficticio',
            'status' => 'open',
        ]);
        $other->rotateWebhookSecret();

        postConnectionUpdate('close');
        $this->travel(10)->minutes();
        postConnectionUpdate('close');

        $other = $other->fresh();
        expect($other->status)->toBe('open')
            ->and($other->disconnected_at)->toBeNull()
            ->and($other->disconnect_alerted_at)->toBeNull()
            ->and($this->instance->fresh()->disconnect_alerted_at)->not->toBeNull();
    });

    it('subscribes to the event when the webhook is set', function () {
        Http::fake(['*' => Http::response([], 201)]);

        (new EvolutionApiProvider)->setWebhook('condo-monitor', 'http://nginx/api/v1/whatsapp/webhook/condo-monitor');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/webhook/set/condo-monitor')
            && $request['webhook']['events'] === ['MESSAGES_UPSERT', 'CONNECTION_UPDATE']);
    });
});

describe('alert', function () {
    it('e-mails the syndics once the drop lasts, once per drop', function () {
        postConnectionUpdate('close');
        Mail::assertNothingOutgoing();

        $this->travel(5)->minutes();
        $this->whatsapp->connectionState = 'close';
        $this->artisan('whatsapp:health')->assertSuccessful();

        Mail::assertQueued(WhatsAppDisconnected::class, 1);
        Mail::assertQueued(WhatsAppDisconnected::class, fn (WhatsAppDisconnected $mail) => $mail->hasTo('sindico@example.com')
            && $mail->disconnectedAt->equalTo($this->now)
            && $mail->queue === 'notifications');

        // Still down: no second alert, from the webhook or the health check.
        $this->travel(5)->minutes();
        $this->artisan('whatsapp:health')->assertSuccessful();
        postConnectionUpdate('connecting');
        $this->travel(30)->minutes();
        $this->artisan('whatsapp:health')->assertSuccessful();

        Mail::assertQueued(WhatsAppDisconnected::class, 1);
        expect($this->instance->fresh()->disconnected_at->equalTo($this->now))->toBeTrue();
    });

    it('never sends WhatsApp about the drop', function () {
        $this->whatsapp->connectionState = 'close';
        $this->artisan('whatsapp:health');
        $this->travel(10)->minutes();
        $this->artisan('whatsapp:health');
        $this->whatsapp->connectionState = 'open';
        $this->artisan('whatsapp:health');

        Mail::assertQueued(WhatsAppDisconnected::class, 1);
        expect($this->whatsapp->sent)->toBe([]);
    });

    it('tells of the reconnection once, and alerts the next drop again', function () {
        $this->whatsapp->connectionState = 'close';
        $this->artisan('whatsapp:health');
        $this->travel(6)->minutes();
        $this->artisan('whatsapp:health');

        $this->travel(1)->minutes();
        postConnectionUpdate('open');
        postConnectionUpdate('open');

        Mail::assertQueued(WhatsAppReconnected::class, 1);
        Mail::assertQueued(WhatsAppReconnected::class, fn (WhatsAppReconnected $mail) => $mail->disconnectedAt->equalTo($this->now));
        $instance = $this->instance->fresh();
        expect($instance->disconnected_at)->toBeNull()
            ->and($instance->disconnect_alerted_at)->toBeNull();

        // A new drop is a new alert.
        $this->travel(1)->hours();
        postConnectionUpdate('close');
        $this->travel(5)->minutes();
        postConnectionUpdate('close');

        Mail::assertQueued(WhatsAppDisconnected::class, 2);
    });

    it('does not tell of a reconnection that was never alerted', function () {
        postConnectionUpdate('close');
        $this->travel(2)->minutes();
        postConnectionUpdate('open');

        Mail::assertNothingOutgoing();
    });

    it('does not alert an instance that was never connected', function () {
        $this->instance->forceFill(['status' => 'connecting'])->save();

        postConnectionUpdate('close');
        $this->travel(1)->hours();
        $this->whatsapp->connectionState = 'close';
        $this->artisan('whatsapp:health');

        expect($this->instance->fresh()->disconnected_at)->toBeNull();
        Mail::assertNothingOutgoing();
    });

    it('goes only to active syndics with an e-mail of the condominium', function () {
        $noEmail = User::factory()->create(['email' => null]);
        Membership::factory()->syndic()->create(['user_id' => $noEmail->id, 'condominium_id' => $this->condo->id]);
        $inactive = User::factory()->create(['email' => 'inativo@example.com']);
        Membership::factory()->syndic()->inactive()->create(['user_id' => $inactive->id, 'condominium_id' => $this->condo->id]);
        $resident = User::factory()->create(['email' => 'morador@example.com']);
        Membership::factory()->resident()->create(['user_id' => $resident->id, 'condominium_id' => $this->condo->id]);
        $otherSyndic = User::factory()->create(['email' => 'outro@example.com']);
        Membership::factory()->syndic()->create(['user_id' => $otherSyndic->id, 'condominium_id' => Condominium::factory()->create()->id]);
        $second = User::factory()->create(['email' => 'sindica2@example.com']);
        Membership::factory()->syndic()->create(['user_id' => $second->id, 'condominium_id' => $this->condo->id]);

        $this->whatsapp->connectionState = 'close';
        $this->artisan('whatsapp:health');
        $this->travel(5)->minutes();
        $this->artisan('whatsapp:health');

        Mail::assertQueued(WhatsAppDisconnected::class, 2);
        foreach (['sindico@example.com', 'sindica2@example.com'] as $email) {
            Mail::assertQueued(WhatsAppDisconnected::class, fn ($mail) => $mail->hasTo($email) && count($mail->to) === 1);
        }
    });

    it('keeps the drop in the panel when no syndic has an e-mail', function () {
        $this->syndic->forceFill(['email' => null])->save();

        $this->whatsapp->connectionState = 'close';
        $this->artisan('whatsapp:health');
        $this->travel(5)->minutes();
        $this->artisan('whatsapp:health');

        Mail::assertNothingOutgoing();
        expect($this->instance->fresh()->disconnect_alerted_at)->not->toBeNull();
    });

    it('says in portuguese since when and how to reconnect', function () {
        $mail = new WhatsAppDisconnected($this->condo, $this->now);

        $mail->assertHasSubject('WhatsApp do Residencial Teste desconectado');
        // 15:00 UTC is 12:00 in São Paulo.
        $mail->assertSeeInText('desconectado desde 19/12/2026 12:00');
        $mail->assertSeeInText('leia o QR code');

        (new WhatsAppReconnected($this->condo, $this->now))
            ->assertSeeInText('conectado de novo');
    });
});

describe('whatsapp:health', function () {
    it('asks the state of every instance and stores it', function () {
        $other = WhatsappInstance::create([
            'condominium_id' => Condominium::factory()->create()->id,
            'instance_id' => 'condo-outro',
            'instance_token' => 'token-ficticio',
            'status' => 'connecting',
        ]);
        $this->whatsapp->connectionState = 'open';

        $this->artisan('whatsapp:health')
            ->expectsOutput('2 instance(s) checked, 0 not connected, 0 failed.')
            ->assertSuccessful();

        expect($this->whatsapp->stateChecks)->toEqualCanonicalizing(['condo-monitor', 'condo-outro'])
            ->and($other->fresh()->status)->toBe('open')
            ->and($other->fresh()->status_checked_at->equalTo($this->now))->toBeTrue();
    });

    it('keeps the state when the provider cannot be reached', function () {
        $this->whatsapp->connectionStateFailure = new ConnectionException('Evolution fora do ar');

        $this->artisan('whatsapp:health')
            ->expectsOutput('0 instance(s) checked, 0 not connected, 1 failed.')
            ->assertSuccessful();

        expect($this->instance->fresh()->status)->toBe('open');
        Mail::assertNothingOutgoing();
    });

    it('alerts on the run five minutes later even if it starts a bit early', function () {
        $this->whatsapp->connectionState = 'close';
        $this->artisan('whatsapp:health');

        $this->travel(4)->minutes();
        $this->travel(50)->seconds();
        $this->artisan('whatsapp:health');

        Mail::assertQueued(WhatsAppDisconnected::class, 1);
    });

    it('asks Evolution and reads its answer', function () {
        config(['whatsapp.evolution.url' => 'http://evolution.test', 'whatsapp.evolution.key' => 'key']);
        Http::fake([
            '*/connectionState/condo-aberta' => Http::response(['instance' => ['state' => 'open']]),
            '*/connectionState/condo-sumida' => Http::response(['message' => 'not found'], 404),
            '*/connectionState/condo-erro' => Http::response(['error' => 'boom'], 500),
            '*/connectionState/condo-chave' => Http::response(['error' => 'unauthorized'], 401),
            '*/connectionState/condo-lenta' => fn () => throw new ConnectionException('timeout'),
        ]);
        $evolution = new EvolutionApiProvider;

        expect($evolution->getConnectionState('condo-aberta'))->toBe('open')
            ->and($evolution->getConnectionState('condo-sumida'))->toBe('close')
            ->and(fn () => $evolution->getConnectionState('condo-erro'))->toThrow(RequestException::class)
            ->and(fn () => $evolution->getConnectionState('condo-chave'))->toThrow(RequestException::class)
            ->and(fn () => $evolution->getConnectionState('condo-lenta'))->toThrow(ConnectionException::class);
    });

    it('runs every five minutes', function () {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command, 'whatsapp:health'));

        expect($event)->not->toBeNull()
            ->and($event->expression)->toBe('*/5 * * * *');
    });
});

describe('panel', function () {
    it('the summary says since when it is down', function () {
        postConnectionUpdate('close');
        Cache::flush();

        actingAsSyndic($this->condo)->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.whatsapp', [
                'status' => 'close',
                'connected' => false,
                'disconnected_since' => '2026-12-19T15:00:00.000000Z',
                'checked_at' => '2026-12-19T15:00:00.000000Z',
            ]);
    });

    it('a drop seen on the WhatsApp screen is a drop too', function () {
        $this->whatsapp->connectionState = 'close';

        actingAsSyndic($this->condo)->getJson('/api/v1/whatsapp/instance')
            ->assertOk()
            ->assertJsonPath('status', 'close');

        expect($this->instance->fresh()->disconnected_at->equalTo($this->now))->toBeTrue();

        $this->travel(5)->minutes();
        $this->artisan('whatsapp:health');

        // Once to each syndic: the one of beforeEach and the one acting.
        Mail::assertQueued(WhatsAppDisconnected::class, 2);
        Mail::assertQueued(WhatsAppDisconnected::class, fn ($mail) => $mail->hasTo('sindico@example.com'));
    });
});
