<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppProviderInterface;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * In-memory provider for tests and for running the bot without a phone
 * (WHATSAPP_PROVIDER=fake). Records every message and can be told to fail.
 */
class FakeWhatsAppProvider implements WhatsAppProviderInterface
{
    /** @var list<array{instance: string, to: string, text: string, id: string}> */
    public array $sent = [];

    /** @var list<Throwable> failures to throw, one per upcoming send */
    private array $failures = [];

    /**
     * Make the next $times sends throw $error (a RuntimeException by default).
     */
    public function failNext(int $times = 1, ?Throwable $error = null): static
    {
        for ($i = 0; $i < $times; $i++) {
            $this->failures[] = $error ?? new RuntimeException('Fake provider failure');
        }

        return $this;
    }

    /** @return list<string> */
    public function texts(): array
    {
        return array_column($this->sent, 'text');
    }

    public function lastText(): ?string
    {
        return $this->sent === [] ? null : end($this->sent)['text'];
    }

    public function extractPayloadData(array $payload): ?array
    {
        return (new EvolutionApiProvider)->extractPayloadData($payload);
    }

    public function sendMessage(string $instance, string $to, string $text): ?string
    {
        if ($failure = array_shift($this->failures)) {
            throw $failure;
        }

        // Unique across worker restarts: provider_message_id is unique.
        $id = 'FAKE-'.Str::ulid();
        $this->sent[] = compact('instance', 'to', 'text', 'id');

        return $id;
    }

    public function createInstance(string $instance): array
    {
        return ['instance' => ['instanceName' => $instance]];
    }

    public function getConnectionState(string $instance): string
    {
        return 'open';
    }

    public function getQrCode(string $instance): ?string
    {
        return null;
    }

    /** @var array<string, array{url: string, headers: array}> webhooks set, by instance */
    public array $webhooks = [];

    public function setWebhook(string $instance, string $url, array $headers = []): void
    {
        $this->webhooks[$instance] = compact('url', 'headers');
    }
}
