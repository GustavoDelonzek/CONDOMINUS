<?php

namespace App\Console\Commands;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\WhatsAppConnectionMonitor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the provider for the state of every WhatsApp instance (#47). Catches
 * the drops whose CONNECTION_UPDATE never arrived (instances whose webhook
 * predates the event, Evolution restarted) and sends the alert once a drop
 * has lasted long enough (WhatsAppConnectionMonitor).
 *
 * When the provider cannot be reached the stored state is kept and the
 * failure is logged: the next run tries again.
 */
class CheckWhatsAppHealth extends Command
{
    protected $signature = 'whatsapp:health';

    protected $description = 'Check the connection of every WhatsApp instance and alert the syndics of drops';

    public function handle(WhatsAppProviderInterface $whatsapp, WhatsAppConnectionMonitor $monitor): int
    {
        $checked = 0;
        $disconnected = 0;
        $failed = 0;

        WhatsappInstance::query()->chunkById(100, function ($instances) use ($whatsapp, $monitor, &$checked, &$disconnected, &$failed) {
            foreach ($instances as $instance) {
                try {
                    $monitor->record($instance, $whatsapp->getConnectionState($instance->instance_id));
                } catch (Throwable $e) {
                    $failed++;
                    Log::warning('WhatsApp health check failed', [
                        'condominium_id' => $instance->condominium_id,
                        'instance' => $instance->instance_id,
                        'error' => $e->getMessage(),
                    ]);

                    continue;
                }

                $checked++;
                $disconnected += (int) ! $instance->isConnected();
            }
        });

        $this->info("{$checked} instance(s) checked, {$disconnected} not connected, {$failed} failed.");

        return self::SUCCESS;
    }
}
