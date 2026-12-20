<?php

namespace App\Contracts;

use App\Services\WhatsApp\MediaFile;

interface WhatsAppProviderInterface
{
    /**
     * The resident message in a webhook payload, or null when there is
     * none to answer: phone, jid, type (text, image, audio, sticker, video,
     * document, location or contact), text (the caption for media, maybe
     * empty) and message_id.
     *
     * @return array{phone: string, jid: string, type: string, text: string, message_id: ?string}|null
     */
    public function extractPayloadData(array $payload): ?array;

    /**
     * The connection state in a connection event of the webhook ("open",
     * "connecting", "close"), or null when the payload is not one (#47).
     */
    public function extractConnectionState(array $payload): ?string;

    /**
     * Send a text message and return the provider's message id.
     *
     * Throws when the message was not accepted (HTTP error or connection
     * failure), so the sending job can retry or mark it failed (#36).
     */
    public function sendMessage(string $instance, string $to, string $text): ?string;

    /**
     * The file of the media message $messageId (the message_id given by
     * extractPayloadData) received by $instance (#11).
     *
     * Throws when the provider does not deliver it, so the caller can retry.
     */
    public function downloadMedia(string $instance, string $messageId): MediaFile;

    public function createInstance(string $instance): array;

    /**
     * The instance's connection state ("open" when connected). Throws when
     * the provider cannot be reached.
     */
    public function getConnectionState(string $instance): string;

    public function getQrCode(string $instance): ?string;

    /**
     * The JID of the number connected to the instance (the bot's own
     * number), or null when none is connected (#44: wa.me link).
     */
    public function getConnectedJid(string $instance): ?string;

    /**
     * Point the instance's webhook at $url; $headers go with every call.
     */
    public function setWebhook(string $instance, string $url, array $headers = []): void;
}
