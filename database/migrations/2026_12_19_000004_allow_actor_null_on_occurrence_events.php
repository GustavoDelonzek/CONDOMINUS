<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The FK actor_user_id -> users is ON DELETE SET NULL, which is an
     * UPDATE on occurrence_events and was refused by the append-only
     * trigger: a user with events could never be hard deleted (#39 review).
     * The trigger now lets through an update that only clears the actor.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION occurrence_events_append_only() RETURNS trigger AS $$
            BEGIN
                IF OLD.actor_user_id IS NOT NULL AND NEW.actor_user_id IS NULL
                   AND to_jsonb(NEW) - 'actor_user_id' = to_jsonb(OLD) - 'actor_user_id' THEN
                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'occurrence_events is append-only';
            END;
            $$ LANGUAGE plpgsql;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION occurrence_events_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'occurrence_events is append-only';
            END;
            $$ LANGUAGE plpgsql;
            SQL);
    }
};
