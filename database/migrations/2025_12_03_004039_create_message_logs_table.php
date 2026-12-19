<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('condominium_id')->constrained('condominiums')->cascadeOnDelete();
            $table->string('phone_number');
            $table->string('chat_lid')->nullable();
            $table->string('direction'); // inbound, outbound
            // Envio (#36): queued, sent, failed. Mensagens recebidas ficam como received.
            $table->string('status')->default('queued');
            // Id da mensagem no provider; único para deduplicar o webhook (#14).
            $table->string('provider_message_id')->nullable()->unique();
            $table->text('error')->nullable();
            $table->text('content');
            $table->text('media_url')->nullable();
            $table->softDeletesTz();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_logs');
    }
};
