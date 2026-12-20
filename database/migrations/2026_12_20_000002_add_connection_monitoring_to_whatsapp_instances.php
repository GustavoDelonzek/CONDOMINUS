<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Monitoring of the WhatsApp connection (#47).
     *
     * status_checked_at: when the state was last received (CONNECTION_UPDATE
     * webhook) or asked (health check, panel). disconnected_at: since when a
     * connected instance is down, null while connected. disconnect_alerted_at:
     * when the syndics were told of this drop, so one drop gives one alert.
     */
    public function up(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->timestampTz('status_checked_at')->nullable();
            $table->timestampTz('disconnected_at')->nullable();
            $table->timestampTz('disconnect_alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table) {
            $table->dropColumn(['status_checked_at', 'disconnected_at', 'disconnect_alerted_at']);
        });
    }
};
