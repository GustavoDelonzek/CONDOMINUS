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

    public function extractConnectionState(array $payload): ?string
    {
        return (new EvolutionApiProvider)->extractConnectionState($payload);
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

    /** @var array<string, MediaFile> media the fake can deliver, by message id */
    private array $media = [];

    /** @var list<array{instance: string, message_id: string}> */
    public array $downloads = [];

    private int $downloadFailures = 0;

    /** Make the next $times downloads throw. */
    public function failNextDownload(int $times = 1): static
    {
        $this->downloadFailures += $times;

        return $this;
    }

    /**
     * Make the media message $messageId downloadable (#11).
     */
    public function withMedia(string $messageId, string $contents, ?string $mimetype = 'image/jpeg'): static
    {
        $this->media[$messageId] = new MediaFile($contents, $mimetype);

        return $this;
    }

    public function downloadMedia(string $instance, string $messageId): MediaFile
    {
        $this->downloads[] = ['instance' => $instance, 'message_id' => $messageId];

        if ($this->downloadFailures > 0) {
            $this->downloadFailures--;

            throw new RuntimeException('Fake provider download failure');
        }

        return $this->media[$messageId]
            ?? throw new RuntimeException("Fake provider has no media for message {$messageId}.");
    }

    public function createInstance(string $instance): array
    {
        return ['instance' => ['instanceName' => $instance]];
    }

    /** What getConnectionState() answers, for every instance. */
    public string $connectionState = 'open';

    /** When set, getConnectionState() throws it, as an unreachable provider. */
    public ?Throwable $connectionStateFailure = null;

    /** @var list<string> instances whose state was asked */
    public array $stateChecks = [];

    public function getConnectionState(string $instance): string
    {
        $this->stateChecks[] = $instance;

        if ($this->connectionStateFailure) {
            throw $this->connectionStateFailure;
        }

        return $this->connectionState;
    }

    public function getQrCode(string $instance): ?string
    {
        return null;
    }

    /** The bot's own number, as getConnectedJid() returns it; null when none is connected. */
    public ?string $connectedJid = null;

    /** When set, getConnectedJid() throws it, as a provider failure. */
    public ?Throwable $connectedJidFailure = null;

    public function getConnectedJid(string $instance): ?string
    {
        if ($this->connectedJidFailure) {
            throw $this->connectedJidFailure;
        }

        return $this->connectedJid;
    }

    /** @var array<string, array{url: string, headers: array}> webhooks set, by instance */
    public array $webhooks = [];

    public function setWebhook(string $instance, string $url, array $headers = []): void
    {
        $this->webhooks[$instance] = compact('url', 'headers');
    }
}
