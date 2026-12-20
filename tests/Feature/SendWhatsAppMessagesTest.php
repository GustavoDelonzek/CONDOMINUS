<?php

use App\Enums\MessageStatus;
use App\Jobs\SendWhatsAppMessages;
use App\Models\Condominium;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\EvolutionApiProvider;
use App\Services\WhatsApp\OutgoingMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/*
| Reliable sending with status (#36): the provider throws on failure, the
| job retries without resending, and message_logs tells the truth.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->user = User::factory()->create(['phone_number' => '+5541999998888']);
    $this->whatsapp = fakeWhatsApp();
});

function loggedMessage(string $text): OutgoingMessage
{
    return OutgoingMessage::logged(test()->condo->id, test()->user->id, '5541999998888', $text);
}

function statusOf(OutgoingMessage $message): MessageStatus
{
    return MessageLog::find($message->messageLogId)->status;
}

describe('EvolutionApiProvider', function () {
    it('returns the provider message id', function () {
        Http::fake(['*/message/sendText/*' => Http::response(['key' => ['id' => 'BAE5ABC']], 201)]);

        $id = (new EvolutionApiProvider)->sendMessage('inst', '5541999998888', 'oi');

        expect($id)->toBe('BAE5ABC');
        Http::assertSent(fn ($request) => $request['number'] === '5541999998888@s.whatsapp.net');
    });

    it('throws when the API answers with an error', function () {
        Http::fake(['*' => Http::response(['error' => 'boom'], 500)]);

        (new EvolutionApiProvider)->sendMessage('inst', '5541999998888', 'oi');
    })->throws(RequestException::class);

    it('throws when the API cannot be reached', function () {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        (new EvolutionApiProvider)->sendMessage('inst', '5541999998888', 'oi');
    })->throws(ConnectionException::class);
});

it('sends in order and logs each message as sent with the provider id', function () {
    $first = loggedMessage('primeira');
    $second = loggedMessage('segunda');

    (new SendWhatsAppMessages('inst', [$first, $second]))->handle($this->whatsapp);

    expect($this->whatsapp->texts())->toBe(['primeira', 'segunda'])
        ->and(MessageLog::find($first->messageLogId))
        ->status->toBe(MessageStatus::SENT)
        ->provider_message_id->toBe($this->whatsapp->sent[0]['id'])
        ->and(MessageLog::find($second->messageLogId)->provider_message_id)->toBe($this->whatsapp->sent[1]['id']);
});

it('logs a message as queued until the provider accepts it', function () {
    expect(statusOf(loggedMessage('oi')))->toBe(MessageStatus::QUEUED);
});

it('retries a transient failure without sending twice or out of order', function () {
    $first = loggedMessage('primeira');
    $second = loggedMessage('segunda');
    $job = fn () => (new SendWhatsAppMessages('inst', [$first, $second]))->withFakeQueueInteractions();

    // Attempt 1: "primeira" goes out, "segunda" times out and the job throws,
    // so the queue retries it.
    $flaky = new class($this->whatsapp) implements App\Contracts\WhatsAppProviderInterface
    {
        public function __construct(private App\Services\WhatsApp\FakeWhatsAppProvider $inner) {}

        public function sendMessage(string $instance, string $to, string $text): ?string
        {
            return $text === 'segunda'
                ? throw new RuntimeException('timeout')
                : $this->inner->sendMessage($instance, $to, $text);
        }

        public function extractPayloadData(array $payload): ?array
        {
            return null;
        }

        public function extractConnectionState(array $payload): ?string
        {
            return null;
        }

        public function createInstance(string $instance): array
        {
            return [];
        }

        public function getConnectionState(string $instance): string
        {
            return 'open';
        }

        public function getQrCode(string $instance): ?string
        {
            return null;
        }

        public function getConnectedJid(string $instance): ?string
        {
            return null;
        }

        public function setWebhook(string $instance, string $url, array $headers = []): void {}

        public function downloadMedia(string $instance, string $messageId): App\Services\WhatsApp\MediaFile
        {
            return $this->inner->downloadMedia($instance, $messageId);
        }
    };
    expect(fn () => $job()->handle($flaky))->toThrow(RuntimeException::class);
    expect(statusOf($first))->toBe(MessageStatus::SENT)
        ->and(statusOf($second))->toBe(MessageStatus::QUEUED);

    // Attempt 2: "primeira" is skipped, "segunda" goes out.
    $job()->handle($this->whatsapp);

    expect($this->whatsapp->texts())->toBe(['primeira', 'segunda'])
        ->and(statusOf($second))->toBe(MessageStatus::SENT);
});

it('fails at once when the provider rejects the message for good', function () {
    Http::fake(['*' => Http::response(['message' => 'number does not exist'], 400)]);
    app()->instance(App\Contracts\WhatsAppProviderInterface::class, new EvolutionApiProvider);
    $first = loggedMessage('primeira');
    $second = loggedMessage('segunda');

    // Through the queue, so failed() runs as it does in the worker.
    SendWhatsAppMessages::dispatch('inst', [$first, $second]);

    Http::assertSentCount(1);
    expect(statusOf($first))->toBe(MessageStatus::FAILED)
        ->and(statusOf($second))->toBe(MessageStatus::FAILED)
        ->and(MessageLog::find($first->messageLogId)->error)->toContain('400');
});

it('marks a permanent failure as failed without throwing for a retry', function () {
    Http::fake(['*' => Http::response([], 404)]);

    $job = (new SendWhatsAppMessages('inst', [loggedMessage('oi')]))->withFakeQueueInteractions();
    $job->handle(new EvolutionApiProvider);

    $job->assertFailed();
});

it('does not resend when recording the sent status fails', function () {
    $message = loggedMessage('oi');
    // Same provider id already taken: the unique index makes the update fail.
    MessageLog::whereKey(loggedMessage('outra')->messageLogId)->update(['provider_message_id' => 'DUP']);
    $provider = new class extends App\Services\WhatsApp\FakeWhatsAppProvider
    {
        public function sendMessage(string $instance, string $to, string $text): ?string
        {
            parent::sendMessage($instance, $to, $text);

            return 'DUP';
        }
    };

    (new SendWhatsAppMessages('inst', [$message]))->handle($provider);

    expect($provider->sent)->toHaveCount(1);
});

it('puts bot replies on the bot queue and answers on the notifications queue', function () {
    Illuminate\Support\Facades\Queue::fake();
    App\Models\Membership::factory()->resident()->create([
        'user_id' => $this->user->id,
        'condominium_id' => $this->condo->id,
    ]);

    sendFromWhatsApp('5541999998888@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);

    Illuminate\Support\Facades\Queue::assertPushedOn('bot', SendWhatsAppMessages::class);
});

it('leaves a log entry when messages without a log row fail', function () {
    Illuminate\Support\Facades\Log::spy();

    (new SendWhatsAppMessages('inst', [new OutgoingMessage('5521900001111', 'oi')]))
        ->failed(new RuntimeException('timeout'));

    Illuminate\Support\Facades\Log::shouldHaveReceived('error')
        ->withArgs(fn ($message, $context) => $context['to'] === ['+55 21 9****-1111'] && $context['error'] === 'timeout');
});

it('retries rate limiting instead of failing at once', function () {
    Http::fake(['*' => Http::response([], 429)]);

    $job = (new SendWhatsAppMessages('inst', [loggedMessage('oi')]))->withFakeQueueInteractions();

    expect(fn () => $job->handle(new EvolutionApiProvider))->toThrow(RequestException::class);
    $job->assertNotFailed();
});

it('logs every unsent message as failed, with the error, when giving up', function () {
    $sent = loggedMessage('primeira');
    $unsent = loggedMessage('segunda');
    MessageLog::whereKey($sent->messageLogId)->update(['status' => MessageStatus::SENT]);

    (new SendWhatsAppMessages('inst', [$sent, $unsent]))->failed(new RuntimeException('timeout'));

    expect(statusOf($sent))->toBe(MessageStatus::SENT)
        ->and(MessageLog::find($unsent->messageLogId))
        ->status->toBe(MessageStatus::FAILED)
        ->error->toBe('RuntimeException: timeout');
});

describe('bot', function () {
    beforeEach(function () {
        App\Models\Membership::factory()->resident()->create([
            'user_id' => $this->user->id,
            'condominium_id' => $this->condo->id,
        ]);
    });

    it('logs its replies as sent with the provider id', function () {
        sendFromWhatsApp('5541999998888@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);

        $outbound = MessageLog::where('direction', 'outbound')->sole();
        expect($outbound->status)->toBe(MessageStatus::SENT)
            ->and($outbound->provider_message_id)->toBe($this->whatsapp->sent[0]['id'])
            ->and(MessageLog::where('direction', 'inbound')->sole()->status)->toBe(MessageStatus::RECEIVED);
    });

    it('logs the menu sent back when a resident cancels', function () {
        sendFromWhatsApp('5541999998888@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);
        sendFromWhatsApp('5541999998888@s.whatsapp.net', 'sair', $this->condo, $this->whatsapp);

        expect(MessageLog::where('direction', 'outbound')->count())->toBe(2)
            ->and(count($this->whatsapp->sent))->toBe(2);
    });

    it('logs its replies as failed when the provider fails', function () {
        $this->whatsapp->failNext();

        // The sync queue runs the sending job inline and rethrows.
        expect(fn () => sendFromWhatsApp('5541999998888@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp))
            ->toThrow(RuntimeException::class);

        expect(MessageLog::where('direction', 'outbound')->sole())
            ->status->toBe(MessageStatus::FAILED)
            ->error->toContain('Fake provider failure');
    });
});

describe('occurrence answer', function () {
    beforeEach(function () {
        $this->occurrence = Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->user->id,
            'status' => 'open',
        ]);
    });

    function connectInstance(Condominium $condo, string $name): void
    {
        WhatsappInstance::create([
            'condominium_id' => $condo->id,
            'instance_id' => $name,
            'instance_token' => 'token',
            'status' => 'connected',
        ]);
    }

    function answer(Occurrence $occurrence): void
    {
        actingAsSyndic(test()->condo)
            ->patchJson("/api/v1/occurrences/{$occurrence->id}", [
                'status' => 'in_progress',
                'admin_response' => 'Técnico agendado para amanhã.',
                'notify_resident' => true,
            ])
            ->assertSuccessful();
    }

    it('goes to the resident and is logged as sent', function () {
        connectInstance($this->condo, 'condo-inst');
        $this->user->forceFill(['wa_jid' => '554199998888@s.whatsapp.net'])->save();

        answer($this->occurrence);

        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->sent[0])
            ->instance->toBe('condo-inst')
            ->to->toBe('554199998888@s.whatsapp.net')
            ->and(MessageLog::sole()->status)->toBe(MessageStatus::SENT);
    });

    it('is queued on the notifications queue', function () {
        Illuminate\Support\Facades\Queue::fake();
        connectInstance($this->condo, 'condo-inst');

        answer($this->occurrence);

        Illuminate\Support\Facades\Queue::assertPushedOn('notifications', App\Jobs\SendOccurrenceNotification::class);
    });

    it('goes to the number without "+" when the JID is unknown', function () {
        connectInstance($this->condo, 'condo-inst');

        answer($this->occurrence);

        expect($this->whatsapp->sent[0]['to'])->toBe('5541999998888');
    });

    it('is logged as failed without a WhatsApp instance', function () {
        answer($this->occurrence);

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(MessageLog::sole())
            ->status->toBe(MessageStatus::FAILED)
            ->error->toContain('no WhatsApp instance');
    });
});
