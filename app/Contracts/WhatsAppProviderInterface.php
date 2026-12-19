<?php

namespace App\Contracts;

interface WhatsAppProviderInterface
{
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
