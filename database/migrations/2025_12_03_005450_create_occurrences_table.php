<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('occurrences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Protocolo curto por condomínio, exibido como OC-42 (#35). NOT NULL na #35.
            $table->unsignedInteger('number')->nullable();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('condominium_id')->constrained('condominiums')->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->string('category');
            // Por onde a ocorrência entrou, separado do assunto (#40).
            $table->enum('channel', ['whatsapp', 'panel'])->default('panel');
            $table->text('description')->nullable();
            $table->enum('status', ['open', 'in_progress', 'resolved', 'closed'])->default('open');
            $table->enum('priority', ['low', 'medium', 'high'])->default('medium');
            $table->text('admin_response')->nullable();
            $table->timestampTz('responded_at')->nullable();
            // Carimbos para medir tempo de atendimento (#39).
            $table->timestampTz('first_response_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->softDeletesTz();
            $table->timestampsTz();

            $table->unique(['condominium_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('occurrences');
    }
};
