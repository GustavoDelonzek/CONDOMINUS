<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('condominium_id')->constrained('condominiums')->cascadeOnDelete();
            // Protocolo curto por condomínio, exibido como RS-17 (#35). NOT NULL na #35.
            $table->unsignedInteger('number')->nullable();
            $table->foreignUuid('common_area_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('start_time')->nullable();
            $table->timestampTz('end_time')->nullable();
            $table->string('status')->nullable(); // pending, confirmed, canceled, completed, denied
            $table->text('notes')->nullable();
            // Decisão do síndico (#42).
            $table->timestampTz('decided_at')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decision_reason')->nullable();
            $table->softDeletesTz();
            $table->timestampsTz();

            $table->unique(['condominium_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};
