<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only timeline of an occurrence (#39): who did what and when.
     * Replaces the single admin_response that each answer overwrote.
     */
    public function up(): void
    {
        Schema::create('occurrence_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Insertion order: breaks ties between events of the same instant.
            $table->bigInteger('seq')->generatedAs()->always();
            $table->foreignUuid('occurrence_id')->constrained()->cascadeOnDelete();
            // Copied from the occurrence: scoping and metrics without a join.
            $table->foreignUuid('condominium_id')->constrained('condominiums')->cascadeOnDelete();
            $table->enum('type', [
                'created',
                'status_changed',
                'public_reply',
                'internal_note',
                'resident_info',
                'attachment_added',
                'notification_sent',
                'notification_failed',
            ]);
            $table->enum('actor_type', ['resident', 'syndic', 'system']);
            // Null for system events and for answers older than this table.
            $table->foreignUuid('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body')->nullable();
            $table->jsonb('payload')->default('{}');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['occurrence_id', 'created_at', 'seq']);
            $table->index(['condominium_id', 'type', 'created_at']);
        });

        DB::statement("ALTER TABLE occurrence_events ADD CONSTRAINT occurrence_events_payload_object CHECK (jsonb_typeof(payload) = 'object')");

        // Append-only: an event is never rewritten. Deletes stay possible so
        // that removing an occurrence or a condominium still cascades.
        // OR REPLACE: migrate:fresh drops the tables but not the function.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION occurrence_events_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'occurrence_events is append-only';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER occurrence_events_no_update
                BEFORE UPDATE ON occurrence_events
                FOR EACH ROW EXECUTE FUNCTION occurrence_events_append_only();
            SQL);

        // Backfill: every existing occurrence gets its "created" event, and
        // an existing answer becomes a public reply of unknown author.
        DB::statement(<<<'SQL'
            INSERT INTO occurrence_events (id, occurrence_id, condominium_id, type, actor_type, actor_user_id, payload, created_at)
            SELECT gen_random_uuid(), id, condominium_id, 'created', 'resident', user_id,
                   jsonb_build_object('channel', channel, 'backfilled', true), created_at
            FROM occurrences
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO occurrence_events (id, occurrence_id, condominium_id, type, actor_type, body, payload, created_at)
            SELECT gen_random_uuid(), id, condominium_id, 'public_reply', 'syndic', admin_response,
                   jsonb_build_object('backfilled', true), COALESCE(responded_at, updated_at)
            FROM occurrences
            WHERE admin_response IS NOT NULL AND admin_response <> ''
            SQL);

        DB::statement(<<<'SQL'
            UPDATE occurrences SET first_response_at = COALESCE(responded_at, updated_at)
            WHERE first_response_at IS NULL AND admin_response IS NOT NULL AND admin_response <> ''
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('occurrence_events');
        DB::unprepared('DROP FUNCTION IF EXISTS occurrence_events_append_only()');
    }
};
