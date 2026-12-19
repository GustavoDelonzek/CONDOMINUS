<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One attempt at a task in the WhatsApp bot (#43): from the menu to
     * the end of one flow. Replaces the Redis session keyed by phone only
     * (#13) and carries the telemetry of the evaluation (#48).
     */
    public function up(): void
    {
        Schema::create('bot_conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('condominium_id')->constrained('condominiums')->cascadeOnDelete();
            // Restrict: a hard delete must not erase the evaluation data (#48).
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained()->nullOnDelete();
            // Digits as WhatsApp sends them, used to reply.
            $table->string('phone');

            $table->string('state');
            $table->jsonb('data')->default('{}');

            // Telemetry (#48).
            $table->string('flow')->nullable();
            $table->string('outcome')->nullable();
            $table->unsignedInteger('message_count')->default(0);
            $table->unsignedInteger('invalid_input_count')->default(0);

            $table->timestampTz('started_at');
            $table->timestampTz('last_activity_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('ended_at')->nullable();
            $table->timestampsTz();

            $table->index(['condominium_id', 'started_at']);
            $table->index('user_id');
        });

        // At most one open conversation per number in each condominium.
        DB::statement('CREATE UNIQUE INDEX bot_conversations_one_open ON bot_conversations (condominium_id, phone) WHERE ended_at IS NULL');

        // Sweep of idle conversations: only open rows matter.
        DB::statement('CREATE INDEX bot_conversations_open_expires ON bot_conversations (expires_at) WHERE ended_at IS NULL');

        DB::statement("ALTER TABLE bot_conversations ADD CONSTRAINT bot_conversations_data_object CHECK (jsonb_typeof(data) = 'object')");

        // An ended conversation has an outcome, an open one has none.
        DB::statement('ALTER TABLE bot_conversations ADD CONSTRAINT bot_conversations_outcome_when_ended CHECK ((ended_at IS NULL) = (outcome IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_conversations');
    }
};
