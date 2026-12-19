<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppProviderInterface;
use App\Jobs\ProcessWhatsAppMessage;
use App\Models\WhatsappInstance;
use Illuminate\Support\Facades\Cache;
use Throwable;

class WhatsAppService
{
    protected $whatsappProvider;

    public function __construct(WhatsAppProviderInterface $whatsappProvider)
    {
        $this->whatsappProvider = $whatsappProvider;
    }

    public function handleIncomingWebhook(array $payload, WhatsappInstance $instance): bool
    {
        $messageData = $this->whatsappProvider->extractPayloadData($payload);

        if (! $messageData) {
            return false;
        }

        $dedupKey = $this->dedupKey($instance, $messageData['message_id'] ?? null);
        if ($dedupKey && ! Cache::add($dedupKey, true, now()->addDay())) {
            return false;
        }

        try {
            ProcessWhatsAppMessage::dispatch($messageData, $instance->condominium_id, $instance->instance_id)
                ->onQueue('bot');
        } catch (Throwable $e) {
            // Not queued: free the key so the provider's redelivery goes through.
            if ($dedupKey) {
                Cache::forget($dedupKey);
            }

            throw $e;
        }

        return true;
    }

    /**
     * Cache key marking a message as already received (#14), or null when
     * the provider sent no id (such messages cannot be deduplicated).
     *
     * Providers redeliver webhooks they think failed. Cache::add is atomic
     * (SET NX on Redis, insert-or-ignore on the database store), so of two
     * concurrent deliveries only one goes on. Keys last a day, per instance.
     */
    private function dedupKey(WhatsappInstance $instance, ?string $messageId): ?string
    {
        return $messageId ? "whatsapp:seen:{$instance->instance_id}:{$messageId}" : null;
    }
}
