<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppProviderInterface;
use Illuminate\Support\Facades\Http;
use RuntimeException;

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
        // Status updates and channels ("status@broadcast", "...@newsletter")
        // are not conversations either.
        if ($rawRemoteJid && (str_ends_with($rawRemoteJid, '@g.us')
            || str_ends_with($rawRemoteJid, '@broadcast')
            || str_ends_with($rawRemoteJid, '@newsletter'))) {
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

        $message = $this->unwrap(data_get($payload, 'data.message') ?? []);

        // First non-empty: a message may carry an empty "conversation" next
        // to the real text in extendedTextMessage.
        $text = collect([data_get($message, 'conversation'), data_get($message, 'extendedTextMessage.text')])
            ->first(fn ($value) => is_string($value) && trim($value) !== '');

        $type = $text !== null ? 'text' : $this->mediaType($message);

        // Reactions, edits, deletions and receipts are not messages to answer.
        if ($phone === '' || $type === null) {
            return null;
        }

        return [
            'phone' => $phone,
            'jid' => $remoteJid,
            // Media keep their caption, when there is one (#34).
            'type' => $type,
            'text' => $type === 'text' ? $text : (string) $this->caption($message),
            // Provider id of the message, for deduplication (#14).
            'message_id' => data_get($payload, 'data.key.id'),
        ];
    }

    /**
     * Evolution sends "connection.update" with data.state "open",
     * "connecting" or "close" (and data.statusReason) (#47).
     */
    public function extractConnectionState(array $payload): ?string
    {
        $event = strtolower(str_replace('_', '.', (string) data_get($payload, 'event')));
        $state = data_get($payload, 'data.state');

        if ($event !== 'connection.update' || ! is_string($state) || trim($state) === '') {
            return null;
        }

        return self::normalizeState($state);
    }

    /** "open", "connecting" or "close"; anything else is not connected. */
    private static function normalizeState(mixed $state): string
    {
        $state = is_string($state) ? strtolower(trim($state)) : '';

        return in_array($state, ['open', 'connecting', 'close'], true) ? $state : 'close';
    }

    /**
     * The message inside the wrappers WhatsApp puts around some of them:
     * disappearing messages, view once, documents with a caption.
     */
    private function unwrap(array $message): array
    {
        $wrappers = ['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'viewOnceMessageV2Extension', 'documentWithCaptionMessage'];

        for ($depth = 0; $depth < 3; $depth++) {
            $inner = null;
            foreach ($wrappers as $wrapper) {
                if (is_array($message[$wrapper]['message'] ?? null)) {
                    $inner = $message[$wrapper]['message'];
                    break;
                }
            }
            $inner ??= is_array($message['message'] ?? null) ? $message['message'] : null;

            if ($inner === null) {
                break;
            }
            $message = $inner;
        }

        return $message;
    }

    /**
     * Kind of a message without text, or null when it is none the bot
     * should answer.
     */
    private function mediaType(array $message): ?string
    {
        $kinds = [
            'imageMessage' => 'image',
            'audioMessage' => 'audio',
            'pttMessage' => 'audio',
            'stickerMessage' => 'sticker',
            'videoMessage' => 'video',
            'ptvMessage' => 'video',
            'documentMessage' => 'document',
            'locationMessage' => 'location',
            'liveLocationMessage' => 'location',
            'contactMessage' => 'contact',
            'contactsArrayMessage' => 'contact',
        ];

        foreach ($kinds as $key => $kind) {
            if (isset($message[$key])) {
                return $kind;
            }
        }

        return null;
    }

    private function caption(array $message): ?string
    {
        foreach (['imageMessage', 'videoMessage', 'documentMessage'] as $key) {
            if (isset($message[$key]['caption'])) {
                return $message[$key]['caption'];
            }
        }

        return null;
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

    /**
     * Evolution 2.3.7 (the pinned image): POST /chat/getBase64FromMediaMessage
     * with only the key id. Evolution finds the message in its own database
     * (DATABASE_SAVE_DATA_NEW_MESSAGE), decrypts the WhatsApp media and
     * answers 201 with {mediaType, fileName, mimetype, base64, ...}. The
     * media URL in the webhook payload points to an encrypted file.
     */
    public function downloadMedia(string $instance, string $messageId): MediaFile
    {
        $url = config('whatsapp.evolution.url');
        $apiKey = config('whatsapp.evolution.key');

        $response = Http::withHeaders([
            'apikey' => $apiKey,
            'Content-Type' => 'application/json',
        ])
            ->connectTimeout(5)
            ->timeout(30)
            ->post("{$url}/chat/getBase64FromMediaMessage/{$instance}", [
                'message' => ['key' => ['id' => $messageId]],
                'convertToMp4' => false,
            ])
            ->throw();

        $base64 = data_get($response->json(), 'base64');
        $contents = is_string($base64) ? base64_decode($base64, true) : false;

        if ($contents === false || $contents === '') {
            throw new RuntimeException("Evolution returned no media for message {$messageId}.");
        }

        return new MediaFile(
            $contents,
            data_get($response->json(), 'mimetype'),
            data_get($response->json(), 'fileName'),
        );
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
            // The bot answers people only, and needs nothing from before (#97).
            'groupsIgnore' => true,
            'syncFullHistory' => false,
        ]);

        return $response->json() ?? [];
    }

    public function getConnectionState(string $instance): string
    {
        $url = config('whatsapp.evolution.url');
        $apiKey = config('whatsapp.evolution.key');

        // Short timeouts: the health check (#47) asks every instance in turn.
        $response = Http::withHeaders(['apikey' => $apiKey])
            ->connectTimeout(5)
            ->timeout(10)
            ->get("{$url}/instance/connectionState/{$instance}");

        // Only a missing instance is "close". An error of the API (wrong key,
        // 5xx, proxy during a restart) says nothing about the session: it
        // throws, and the health check keeps the last state known.
        if ($response->status() !== 404) {
            $response->throw();
        }

        return self::normalizeState(data_get($response->json(), 'instance.state'));
    }

    public function getQrCode(string $instance): ?string
    {
        $url = config('whatsapp.evolution.url');
        $apiKey = config('whatsapp.evolution.key');

        $response = Http::withHeaders(['apikey' => $apiKey])
            ->get("{$url}/instance/connect/{$instance}");

        return data_get($response->json(), 'base64');
    }

    public function getConnectedJid(string $instance): ?string
    {
        $url = config('whatsapp.evolution.url');
        $apiKey = config('whatsapp.evolution.key');

        // Same short timeouts as getConnectionState(): the status screen
        // asks for the number on every load while the state is open.
        $response = Http::withHeaders(['apikey' => $apiKey])
            ->connectTimeout(5)
            ->timeout(10)
            ->get("{$url}/instance/fetchInstances", ['instanceName' => $instance])
            ->throw();

        // The filter is not trusted: another condominium's bot must never be
        // returned. Evolution v2 lists instances with "name"/"ownerJid"; v1
        // had "instance.instanceName"/"instance.owner".
        $item = collect((array) $response->json())->first(fn ($item) => is_array($item)
            && (data_get($item, 'name') ?? data_get($item, 'instance.instanceName')) === $instance);

        $jid = data_get($item, 'ownerJid') ?? data_get($item, 'instance.owner');

        return is_string($jid) && $jid !== '' ? $jid : null;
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
                // CONNECTION_UPDATE: the drop is known at once (#47).
                'events' => ['MESSAGES_UPSERT', 'CONNECTION_UPDATE'],
            ],
        ])->throw();
    }
}
