<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_instances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('condominium_id')->unique()->constrained('condominiums')->cascadeOnDelete();
            $table->string('instance_id')->unique();
            $table->string('instance_token');
            // SHA-256 of the secret Evolution sends in X-Webhook-Secret (#8).
            $table->string('webhook_secret_hash', 64)->nullable();
            $table->string('status'); // connected, disconnected, qrcode
            $table->string('phone_number_connected')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_instances');
    }
};
