<?php

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/*
| Webhook authentication (#8) and deduplication of redelivered messages (#14).
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->instance = WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-a',
        'instance_token' => 'token',
        'status' => 'open',
    ]);
    $this->secret = $this->instance->rotateWebhookSecret();
});

function evolutionMessage(string $id = 'MSG-1', string $text = 'oi', string $jid = '5541999998888@s.whatsapp.net'): array
{
    return [
        'event' => 'messages.upsert',
        'instance' => 'condo-a',
        'data' => [
            'key' => ['id' => $id, 'remoteJid' => $jid, 'fromMe' => false],
            'message' => ['conversation' => $text],
        ],
    ];
}

function postWebhook(array $payload, ?string $secret, string $instance = 'condo-a')
{
    return test()->postJson("/api/v1/whatsapp/webhook/{$instance}", $payload, array_filter([
        'X-Webhook-Secret' => $secret,
    ]));
}

describe('authentication', function () {
    it('accepts a call with the instance secret', function () {
        Queue::fake();

        postWebhook(evolutionMessage(), $this->secret)
            ->assertOk()
            ->assertJsonPath('status', 'queued');

        Queue::assertPushed(ProcessWhatsAppMessage::class, 1);
    });

    it('rejects a call without the secret', function () {
        Queue::fake();

        postWebhook(evolutionMessage(), null)->assertUnauthorized();

        Queue::assertNothingPushed();
    });

    it('rejects a call with a wrong secret', function () {
        postWebhook(evolutionMessage(), 'forged')->assertUnauthorized();
    });

    it('rejects the secret of another instance', function () {
        $other = WhatsappInstance::create([
            'condominium_id' => Condominium::factory()->create()->id,
            'instance_id' => 'condo-b',
            'instance_token' => 'token',
            'status' => 'open',
        ]);
        $otherSecret = $other->rotateWebhookSecret();

        postWebhook(evolutionMessage(), $otherSecret)->assertUnauthorized();
    });

    it('answers an unknown instance like a wrong secret', function () {
        postWebhook(evolutionMessage(), $this->secret, 'does-not-exist')->assertUnauthorized();
    });

    it('rejects an instance that has no secret yet', function () {
        $this->instance->forceFill(['webhook_secret_hash' => null])->save();

        postWebhook(evolutionMessage(), $this->secret)->assertUnauthorized();
    });

    it('stores only a hash of the secret', function () {
        expect($this->instance->fresh()->webhook_secret_hash)
            ->toBe(hash('sha256', $this->secret))
            ->not->toBe($this->secret)
            ->and($this->instance->fresh()->toArray())->not->toHaveKey('webhook_secret_hash');
    });

    it('rejects a payload without the event shape', function () {
        postWebhook(['foo' => 'bar'], $this->secret)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['event', 'data']);
    });
});

describe('connecting an instance', function () {
    it('sets the webhook with a secret header and keeps its hash', function () {
        $fake = fakeWhatsApp();
        $condo = Condominium::factory()->create();

        actingAsSyndic($condo)->postJson('/api/v1/whatsapp/instance')->assertOk();

        $name = 'condo-'.$condo->id;
        $secret = $fake->webhooks[$name]['headers']['X-Webhook-Secret'];
        expect($fake->webhooks[$name]['url'])->toEndWith("/api/v1/whatsapp/webhook/{$name}")
            ->and(WhatsappInstance::where('instance_id', $name)->sole()->hasWebhookSecret($secret))->toBeTrue();
    });

    it('gives a secret to an instance created before webhook authentication', function () {
        $fake = fakeWhatsApp();
        $this->instance->forceFill(['webhook_secret_hash' => null])->save();

        actingAsSyndic($this->condo)->postJson('/api/v1/whatsapp/instance')->assertOk();

        $secret = $fake->webhooks['condo-a']['headers']['X-Webhook-Secret'];
        expect($this->instance->fresh()->hasWebhookSecret($secret))->toBeTrue();
    });

    it('keeps the secret of an instance that already has one', function () {
        $fake = fakeWhatsApp();

        actingAsSyndic($this->condo)->postJson('/api/v1/whatsapp/instance')->assertOk();

        expect($fake->webhooks)->toBeEmpty()
            ->and($this->instance->fresh()->hasWebhookSecret($this->secret))->toBeTrue();
    });
});

describe('deduplication', function () {
    it('queues a redelivered message only once', function () {
        Queue::fake();

        postWebhook(evolutionMessage('MSG-7'), $this->secret)->assertJsonPath('status', 'queued');
        postWebhook(evolutionMessage('MSG-7'), $this->secret)
            ->assertOk()
            ->assertJsonPath('status', 'ignored');

        Queue::assertPushed(ProcessWhatsAppMessage::class, 1);
    });

    it('queues different messages from the same resident', function () {
        Queue::fake();

        postWebhook(evolutionMessage('MSG-1'), $this->secret);
        postWebhook(evolutionMessage('MSG-2'), $this->secret);

        Queue::assertPushed(ProcessWhatsAppMessage::class, 2);
    });

    it('scopes message ids by instance', function () {
        Queue::fake();
        $other = WhatsappInstance::create([
            'condominium_id' => Condominium::factory()->create()->id,
            'instance_id' => 'condo-b',
            'instance_token' => 'token',
            'status' => 'open',
        ]);

        postWebhook(evolutionMessage('MSG-1'), $this->secret);
        postWebhook(evolutionMessage('MSG-1'), $other->rotateWebhookSecret(), 'condo-b');

        Queue::assertPushed(ProcessWhatsAppMessage::class, 2);
    });

    it('handles a repeated payload end to end only once', function () {
        $fake = fakeWhatsApp();
        $user = User::factory()->create(['phone_number' => '+5541999998888']);
        Membership::factory()->resident()->create(['user_id' => $user->id, 'condominium_id' => $this->condo->id]);
        Redis::del('session:5541999998888');

        postWebhook(evolutionMessage('MSG-9'), $this->secret);
        postWebhook(evolutionMessage('MSG-9'), $this->secret);

        expect(MessageLog::where('direction', 'inbound')->count())->toBe(1)
            ->and($fake->sent)->toHaveCount(1);
    });

    it('skips a message already logged when the dedup key is gone', function () {
        $fake = fakeWhatsApp();
        $user = User::factory()->create(['phone_number' => '+5541999998888']);
        Membership::factory()->resident()->create(['user_id' => $user->id, 'condominium_id' => $this->condo->id]);
        Redis::del('session:5541999998888');
        $data = ['phone' => '5541999998888', 'jid' => '5541999998888@s.whatsapp.net', 'text' => 'oi', 'message_id' => 'MSG-3'];

        (new ProcessWhatsAppMessage($data, $this->condo->id, 'condo-a'))->handle($fake);
        (new ProcessWhatsAppMessage($data, $this->condo->id, 'condo-a'))->handle($fake);

        expect(MessageLog::where('direction', 'inbound')->count())->toBe(1)
            ->and($fake->sent)->toHaveCount(1);
    });
});

describe('failure paths', function () {
    it('does not store a secret when Evolution rejects the webhook, and retries on the next connect', function () {
        $this->instance->forceFill(['webhook_secret_hash' => null])->save();
        // Fails the first setWebhook, then works.
        $fake = new class extends App\Services\WhatsApp\FakeWhatsAppProvider
        {
            public bool $down = true;

            public function setWebhook(string $instance, string $url, array $headers = []): void
            {
                if ($this->down) {
                    $this->down = false;
                    throw new RuntimeException('Evolution down');
                }
                parent::setWebhook($instance, $url, $headers);
            }
        };
        app()->instance(App\Contracts\WhatsAppProviderInterface::class, $fake);

        actingAsSyndic($this->condo)->postJson('/api/v1/whatsapp/instance')->assertServerError();
        expect($this->instance->fresh()->webhook_secret_hash)->toBeNull();

        actingAsSyndic($this->condo)->postJson('/api/v1/whatsapp/instance')->assertOk();

        $secret = $fake->webhooks['condo-a']['headers']['X-Webhook-Secret'];
        expect($this->instance->fresh()->hasWebhookSecret($secret))->toBeTrue();
    });

    it('lets a redelivery through when the first one could not be queued', function () {
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('Redis down'));

        postWebhook(evolutionMessage('MSG-5'), $this->secret)->assertServerError();

        Queue::swap(new Illuminate\Support\Testing\Fakes\QueueFake(app()));
        postWebhook(evolutionMessage('MSG-5'), $this->secret)->assertJsonPath('status', 'queued');
        Queue::assertPushed(ProcessWhatsAppMessage::class, 1);
    });

    it('logs "sair" from a known resident, so its redelivery is skipped', function () {
        $fake = fakeWhatsApp();
        $user = User::factory()->create(['phone_number' => '+5541999998888']);
        Membership::factory()->resident()->create(['user_id' => $user->id, 'condominium_id' => $this->condo->id]);
        Redis::del('session:5541999998888');
        $message = fn (string $id, string $text) => new ProcessWhatsAppMessage(
            ['phone' => '5541999998888', 'jid' => '5541999998888@s.whatsapp.net', 'text' => $text, 'message_id' => $id],
            $this->condo->id, 'condo-a',
        );

        $message('MSG-A', 'oi')->handle($fake);
        $message('MSG-B', 'sair')->handle($fake);
        $message('MSG-B', 'sair')->handle($fake);

        expect(MessageLog::where('provider_message_id', 'MSG-B')->count())->toBe(1)
            ->and($fake->sent)->toHaveCount(2);
    });
});
