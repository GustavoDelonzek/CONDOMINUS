<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Test session label of a participant of the evaluation (#48), e.g.
     * "P01": the researcher sets it with telemetry:label, the telemetry
     * export carries it, and the SUS/CUQ answers carry the same label. It
     * crosses both without a phone or a name in either file.
     *
     * Keyed by (condominium, user) like bot_conversations: a resident with
     * two units here is still one participant.
     */
    public function up(): void
    {
        Schema::create('telemetry_session_labels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('condominium_id')->constrained('condominiums')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('label', 16);
            $table->timestampsTz();

            $table->unique(['condominium_id', 'user_id']);
            $table->unique(['condominium_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telemetry_session_labels');
    }
};
