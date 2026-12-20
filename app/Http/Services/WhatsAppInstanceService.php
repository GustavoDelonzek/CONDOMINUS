<?php

namespace App\Http\Services;

use App\Contracts\WhatsAppProviderInterface;
use App\Http\Enums\EnumRoleUser;
use App\Http\Middleware\VerifyWhatsAppWebhook;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\WhatsAppConnectionMonitor;
use App\Support\Phone;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

class WhatsAppInstanceService
{
    public function __construct(
        private readonly WhatsAppProviderInterface $whatsapp,
        private readonly WhatsAppConnectionMonitor $connectionMonitor,
    ) {}

    /**
     * The state of the condominium's WhatsApp for the panel. "status" and
     * "phone_number_connected" are the original contract; the rest came
     * with FRONT #22 (#47):
     * - state: "open", "connecting" or "close", null when not configured;
     * - state_live: whether the provider answered now (false: the last
     *   state known, which may be stale; the panel must not trust an "open");
     * - state_checked_at: when the provider last told the state;
     * - phone_number_masked: the bot's number ("+55 42 9****-9043"), asked
     *   to the provider only while it says "open"; null otherwise.
     */
    public function getStatus(Membership $membership): array
    {
        $instance = WhatsappInstance::where('condominium_id', $membership->condominium_id)->first();

        if (! $instance) {
            return [
                'status' => 'not_configured',
                'phone_number_connected' => null,
                'state' => null,
                'state_live' => false,
                'state_checked_at' => null,
                'phone_number_masked' => null,
            ];
        }

        // Through the monitor, so a drop seen here is alerted too (#47).
        // When the provider cannot be reached, show the last state stored.
        $live = false;
        try {
            $this->connectionMonitor->record($instance, $this->whatsapp->getConnectionState($instance->instance_id));
            $live = true;
        } catch (Throwable $e) {
            report($e);
        }

        $state = in_array($instance->status, ['open', 'connecting', 'close'], true) ? $instance->status : 'close';
        // Before the response is built: a new number is stored on the way.
        $masked = $live && $state === WhatsappInstance::CONNECTED
            ? Phone::mask($this->connectedPhone($instance))
            : null;

        return [
            'status' => $instance->status,
            'phone_number_connected' => $instance->phone_number_connected,
            'state' => $state,
            'state_live' => $live,
            'state_checked_at' => $instance->status_checked_at?->toJSON(),
            'phone_number_masked' => $masked,
        ];
    }

    /**
     * The bot's number as the provider tells it now (E.164), kept on the
     * instance when it changes; null when the provider does not say.
     */
    private function connectedPhone(WhatsappInstance $instance): ?string
    {
        try {
            $jid = $this->whatsapp->getConnectedJid($instance->instance_id);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if ($jid === null) {
            return null;
        }

        $phone = Phone::fromWhatsApp($jid);
        if ($phone !== $instance->phone_number_connected) {
            $instance->update(['phone_number_connected' => $phone]);
        }

        return $phone;
    }

    public function connect(Membership $membership, Condominium $condominium): array
    {
        if ($membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        $instance = WhatsappInstance::where('condominium_id', $condominium->id)->first();

        if (! $instance) {
            $instanceName = 'condo-'.$condominium->id;
            $created = $this->whatsapp->createInstance($instanceName);

            $instance = WhatsappInstance::create([
                'condominium_id' => $condominium->id,
                'instance_id' => $instanceName,
                'instance_token' => data_get($created, 'hash', ''),
                'status' => data_get($created, 'instance.status', 'connecting'),
                'phone_number_connected' => null,
            ]);
        }

        // New instances, and those created before #8, get a webhook secret.
        if (! $instance->webhook_secret_hash) {
            $this->configureWebhook($instance);
        }

        // When the provider cannot say, ask for the QR code as before.
        try {
            $state = $this->whatsapp->getConnectionState($instance->instance_id);
            $this->connectionMonitor->record($instance, $state);
        } catch (Throwable $e) {
            report($e);
            $state = null;
        }

        $qrcode = $state === 'open' ? null : $this->whatsapp->getQrCode($instance->instance_id);

        return [
            'status' => $instance->status,
            'qrcode' => $qrcode,
        ];
    }

    /**
     * The wa.me link to the condominium's bot, for the poster with a QR
     * code (#44). The panel draws the QR. The message comes pre-filled:
     * the first one only opens the conversation. The number is asked to
     * the provider while connected, so a new chip is picked up; the last
     * one known is used if the provider does not answer.
     *
     * @return array{status: string, phone_number: ?string, link: ?string, text: string}
     */
    public function inviteLink(Membership $membership): array
    {
        $condominium = Condominium::findOrFail($membership->condominium_id);
        $text = "Olá! Sou morador(a) do {$condominium->name}.";
        $instance = WhatsappInstance::where('condominium_id', $membership->condominium_id)->first();

        if (! $instance) {
            return ['status' => 'not_configured', 'phone_number' => null, 'link' => null, 'text' => $text];
        }

        $this->connectedPhone($instance);

        $phone = $instance->phone_number_connected;
        if (! $phone) {
            return ['status' => 'not_connected', 'phone_number' => null, 'link' => null, 'text' => $text];
        }

        return [
            'status' => 'ok',
            'phone_number' => $phone,
            'link' => 'https://wa.me/'.ltrim($phone, '+').'?text='.rawurlencode($text),
            'text' => $text,
        ];
    }

    public function listMessages(Membership $membership, array $filters): LengthAwarePaginator
    {
        return MessageLog::query()
            ->with(User::withMembershipsIn($membership->condominium_id))
            ->where('condominium_id', $membership->condominium_id)
            ->orderBy('created_at', 'desc')
            ->paginate((int) data_get($filters, 'per_page', 20));
    }

    /**
     * Point the instance's webhook at this app with a fresh secret in the
     * X-Webhook-Secret header (#8). Only the secret's hash is stored.
     */
    private function configureWebhook(WhatsappInstance $instance): void
    {
        // One configuration at a time per instance (a double click on
        // "connect" would otherwise leave Evolution and the database with
        // different secrets).
        Cache::lock("whatsapp:webhook:{$instance->id}", 30)->block(10, function () use ($instance) {
            $instance->refresh();
            if ($instance->webhook_secret_hash) {
                return;
            }

            $url = rtrim(config('whatsapp.internal_url'), '/')
                .'/api/v1/whatsapp/webhook/'.$instance->instance_id;
            $secret = WhatsappInstance::newWebhookSecret();

            // Store the hash only once Evolution has the secret: if this call
            // fails, the next connect tries again instead of locking the
            // instance out with a secret Evolution never received.
            $this->whatsapp->setWebhook($instance->instance_id, $url, [
                VerifyWhatsAppWebhook::HEADER => $secret,
            ]);
            $instance->storeWebhookSecret($secret);
        });
    }
}
