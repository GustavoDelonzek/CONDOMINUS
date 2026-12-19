<?php

namespace App\Contracts;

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
     * Send a text message and return the provider's message id.
     *
     * Throws when the message was not accepted (HTTP error or connection
     * failure), so the sending job can retry or mark it failed (#36).
     */
    public function sendMessage(string $instance, string $to, string $text): ?string;

    public function createInstance(string $instance): array;

    public function getConnectionState(string $instance): string;

    public function getQrCode(string $instance): ?string;

    /**
     * Point the instance's webhook at $url; $headers go with every call.
     */
    public function setWebhook(string $instance, string $url, array $headers = []): void;
}
