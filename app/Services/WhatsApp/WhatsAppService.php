<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppProviderInterface;
use App\Jobs\ProcessWhatsAppMessage;
use App\Models\WhatsappInstance;
use Illuminate\Support\Facades\Cache;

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

        if (! $this->firstDelivery($instance, $messageData['message_id'] ?? null)) {
            return false;
        }

        ProcessWhatsAppMessage::dispatch($messageData, $instance->condominium_id, $instance->instance_id);

        return true;
    }

    /**
     * Whether this is the first time the message reaches us (#14).
     *
     * Providers redeliver webhooks they think failed. Cache::add is atomic
     * (SET NX on Redis), so of two concurrent deliveries only one goes on.
     * The id is remembered for a day, scoped by instance; messages without
     * an id cannot be deduplicated and always go on.
     */
    private function firstDelivery(WhatsappInstance $instance, ?string $messageId): bool
    {
        if (! $messageId) {
            return true;
        }

        return Cache::add("whatsapp:seen:{$instance->instance_id}:{$messageId}", true, now()->addDay());
    }
}
