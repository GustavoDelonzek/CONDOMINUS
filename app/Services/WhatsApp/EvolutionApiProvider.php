<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppProviderInterface;
use Illuminate\Support\Facades\Http;

class EvolutionApiProvider implements WhatsAppProviderInterface
{
    public function extractPayloadData(array $payload): ?array
    {
        $event = data_get($payload, 'event');

        if ($event !== 'messages.upsert') {
            return null;
        }

        $fromMe = data_get($payload, 'data.message.fromMe', data_get($payload, 'data.key.fromMe'));
        if ($fromMe === true) {
            return null;
        }

        // Group chats use a "...@g.us" JID — the bot only talks 1:1 with
        // residents, never inside a group.
        $rawRemoteJid = data_get($payload, 'data.key.remoteJid', data_get($payload, 'data.message.remoteJid'));
        if ($rawRemoteJid && str_ends_with($rawRemoteJid, '@g.us')) {
            return null;
        }

        // WhatsApp's "LID" privacy mode sends the real phone-number JID in
        // remoteJidAlt, while remoteJid becomes an opaque Linked ID that
        // can't be used to send a reply back.
        $remoteJid = data_get($payload, 'data.key.remoteJidAlt') ?? $rawRemoteJid;
        if (! $remoteJid) {
            return null;
        }

        $phone = explode('@', $remoteJid)[0];

        $text = data_get($payload, 'data.message.conversation')
             ?? data_get($payload, 'data.message.extendedTextMessage.text')
             ?? data_get($payload, 'data.message.message.conversation')
             ?? data_get($payload, 'data.message.message.extendedTextMessage.text');

        if ($phone === '' || $text === null || $text === '') {
            return null;
        }

        return [
            'phone' => $phone,
            'jid' => $remoteJid,
            'text' => $text,
            // Provider id of the message, for deduplication (#14).
            'message_id' => data_get($payload, 'data.key.id'),
        ];
    }

    public function sendMessage(string $instance, string $to, string $text): ?string
    {
        $url = config('whatsapp.evolution.url');
        $apiKey = config('whatsapp.evolution.key');

        $remoteJid = $to;
        if (! str_contains($remoteJid, '@')) {
            $remoteJid .= '@s.whatsapp.net';
        }

        // throw() turns non-2xx answers into RequestException; connection
        // failures already throw ConnectionException. Both reach the job (#36).
        // Short timeouts keep a hanging Evolution from holding the worker.
        $response = Http::withHeaders([
            'apikey' => $apiKey,
            'Content-Type' => 'application/json',
        ])
            ->connectTimeout(5)
            ->timeout(10)
            ->post("{$url}/message/sendText/{$instance}", [
                'number' => $remoteJid,
                'text' => $text,
            ])
            ->throw();

        return data_get($response->json(), 'key.id');
    }

    public function createInstance(string $instance): array
    {
        $url = config('whatsapp.evolution.url');
        $apiKey = config('whatsapp.evolution.key');

        $response = Http::withHeaders([
            'apikey' => $apiKey,
            'Content-Type' => 'application/json',
        ])->post("{$url}/instance/create", [
            'instanceName' => $instance,
            'qrcode' => true,
            'integration' => 'WHATSAPP-BAILEYS',
        ]);

        return $response->json() ?? [];
    }

    public function getConnectionState(string $instance): string
    {
        $url = config('whatsapp.evolution.url');
        $apiKey = config('whatsapp.evolution.key');

        $response = Http::withHeaders(['apikey' => $apiKey])
            ->get("{$url}/instance/connectionState/{$instance}");

        return data_get($response->json(), 'instance.state', 'close');
    }

    public function getQrCode(string $instance): ?string
    {
        $url = config('whatsapp.evolution.url');
        $apiKey = config('whatsapp.evolution.key');

        $response = Http::withHeaders(['apikey' => $apiKey])
            ->get("{$url}/instance/connect/{$instance}");

        return data_get($response->json(), 'base64');
    }

    public function setWebhook(string $instance, string $url, array $headers = []): void
    {
        $baseUrl = config('whatsapp.evolution.url');
        $apiKey = config('whatsapp.evolution.key');

        Http::withHeaders([
            'apikey' => $apiKey,
            'Content-Type' => 'application/json',
        ])->post("{$baseUrl}/webhook/set/{$instance}", [
            'webhook' => [
                'url' => $url,
                'enabled' => true,
                // Evolution 2.3.7 sends these headers with every event (#8).
                'headers' => (object) $headers,
                'events' => ['MESSAGES_UPSERT'],
            ],
        ])->throw();
    }
}
