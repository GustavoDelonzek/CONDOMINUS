<?php

namespace App\Services\WhatsApp;

use App\Http\Enums\EnumRoleUser;
use App\Mail\WhatsAppDisconnected;
use App\Mail\WhatsAppReconnected;
use App\Models\Condominium;
use App\Models\User;
use App\Models\WhatsappInstance;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Keeps the state of the WhatsApp connection and tells the syndics when a
 * connected instance goes down (#47).
 *
 * Every state the app learns goes through record(): the CONNECTION_UPDATE
 * webhook, the whatsapp:health command and the panel's WhatsApp screen.
 * A drop is a change from connected ("open") to anything else; it sets
 * disconnected_at. The syndics are told by e-mail once the instance has
 * been down for config('whatsapp.monitor.alert_after_minutes'): WhatsApp
 * restarts its connection on its own now and then, and a drop of a few
 * seconds is no news. One drop gives one alert (disconnect_alerted_at);
 * when an alerted drop ends, they get one notice that it is back. Never by
 * WhatsApp: the number is the one that fell.
 */
class WhatsAppConnectionMonitor
{
    /** Leeway for the scheduler's jitter when comparing with the alert delay. */
    private const SLACK_SECONDS = 30;

    public function record(WhatsappInstance $instance, string $state): void
    {
        $state = trim($state);
        if ($state === '') {
            return;
        }

        $notice = DB::transaction(function () use ($instance, $state) {
            // One writer at a time: a webhook and the health check arriving
            // together must not both send the alert.
            $current = WhatsappInstance::whereKey($instance->getKey())->lockForUpdate()->first();
            if (! $current) {
                return null;
            }

            $now = CarbonImmutable::now();
            $attributes = ['status' => $state, 'status_checked_at' => $now];
            $notice = null;

            if ($state === WhatsappInstance::CONNECTED) {
                if ($current->disconnect_alerted_at !== null) {
                    $notice = ['reconnected', $current->disconnected_at ?? $current->disconnect_alerted_at];
                }
                $attributes['disconnected_at'] = null;
                $attributes['disconnect_alerted_at'] = null;
            } else {
                // Only a connected instance can drop; one that was never
                // connected (waiting for the QR code) is not news.
                if ($current->disconnected_at === null && $current->isConnected()) {
                    $attributes['disconnected_at'] = $now;
                }

                // The health check runs as often as the alert waits; a run a
                // few seconds early must not push the alert to the next one.
                $since = $attributes['disconnected_at'] ?? $current->disconnected_at;
                if ($since !== null
                    && $current->disconnect_alerted_at === null
                    && $since->lessThanOrEqualTo($now->subMinutes(self::alertAfterMinutes())->addSeconds(self::SLACK_SECONDS))) {
                    $attributes['disconnect_alerted_at'] = $now;
                    $notice = ['disconnected', $since];
                }
            }

            $current->forceFill($attributes)->save();
            $instance->setRawAttributes($current->getAttributes(), true);

            return $notice;
        });

        if ($notice !== null) {
            [$kind, $since] = $notice;
            $this->tellSyndics($instance, $kind, $since);
        }
    }

    public static function alertAfterMinutes(): int
    {
        return max(0, (int) config('whatsapp.monitor.alert_after_minutes', 5));
    }

    /**
     * E-mail every active syndic of the condominium who has an e-mail, each
     * on their own message (no one sees the others' addresses). The panel
     * shows the drop to those without one.
     */
    private function tellSyndics(WhatsappInstance $instance, string $kind, CarbonImmutable $since): void
    {
        $condominium = Condominium::find($instance->condominium_id);
        if (! $condominium) {
            return;
        }

        $syndics = User::whereNotNull('email')
            ->where('email', '!=', '')
            ->whereHas('memberships', fn ($query) => $query
                ->where('condominium_id', $condominium->id)
                ->where('role', EnumRoleUser::SYNDIC->value)
                ->where('is_active', true))
            ->get();

        Log::warning($kind === 'disconnected' ? 'WhatsApp instance disconnected' : 'WhatsApp instance reconnected', [
            'condominium_id' => $condominium->id,
            'instance' => $instance->instance_id,
            'status' => $instance->status,
            'disconnected_at' => $since->toJSON(),
            'syndics_emailed' => $syndics->count(),
        ]);

        foreach ($syndics as $syndic) {
            $mail = $kind === 'disconnected'
                ? new WhatsAppDisconnected($condominium, $since)
                : new WhatsAppReconnected($condominium, $since);

            $this->send($syndic, $mail);
        }
    }

    private function send(User $syndic, Mailable $mail): void
    {
        // The state is already stored: a mail that cannot be queued must not
        // undo it nor break the webhook. The panel still shows the drop.
        try {
            Mail::to($syndic->email)->send($mail);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
