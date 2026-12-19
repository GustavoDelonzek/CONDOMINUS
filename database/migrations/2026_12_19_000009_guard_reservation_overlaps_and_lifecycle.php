<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Double booking made impossible by the database (#10) and the
     * reservation lifecycle (#42).
     *
     * - reservations_no_overlap: two rows of the same area that hold the
     *   period (pending, confirmed, blocked) cannot overlap. The range is
     *   [start, end), so 10–11 and 11–12 may coexist. Whatever writes the
     *   row (bot, panel, seed, a race between two of them), Postgres
     *   refuses the second one with SQLSTATE 23P01.
     * - A block of the area by the syndic (#42) is a reservation with
     *   status blocked and no unit or resident; it stays without them when
     *   the syndic lifts it (canceled).
     * - Cancellation stamps, apart from the decision of the syndic.
     */
    public function up(): void
    {
        // Trusted extension (PG 13+): the owner of the database can create it.
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        Schema::table('reservations', function (Blueprint $table) {
            $table->uuid('unit_id')->nullable()->change();
            $table->uuid('user_id')->nullable()->change();
            $table->timestampTz('start_time')->nullable(false)->change();
            $table->timestampTz('end_time')->nullable(false)->change();
            $table->string('status')->nullable(false)->change();

            $table->timestampTz('canceled_at')->nullable();
            $table->foreignUuid('canceled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE reservations ADD CONSTRAINT reservations_status_valid
            CHECK (status IN ('pending', 'confirmed', 'denied', 'canceled', 'completed', 'expired', 'blocked'))
            SQL);

        DB::statement('ALTER TABLE reservations ADD CONSTRAINT reservations_end_after_start CHECK (end_time > start_time)');

        DB::statement(<<<'SQL'
            ALTER TABLE reservations ADD CONSTRAINT reservations_unit_unless_block
            CHECK (status IN ('blocked', 'canceled') OR (unit_id IS NOT NULL AND user_id IS NOT NULL))
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE reservations ADD CONSTRAINT reservations_no_overlap
            EXCLUDE USING gist (common_area_id WITH =, tstzrange(start_time, end_time, '[)') WITH &&)
            WHERE (status IN ('pending', 'confirmed', 'blocked') AND deleted_at IS NULL)
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE reservations DROP CONSTRAINT IF EXISTS reservations_no_overlap');
        DB::statement('ALTER TABLE reservations DROP CONSTRAINT IF EXISTS reservations_unit_unless_block');
        DB::statement('ALTER TABLE reservations DROP CONSTRAINT IF EXISTS reservations_end_after_start');
        DB::statement('ALTER TABLE reservations DROP CONSTRAINT IF EXISTS reservations_status_valid');

        Schema::table('reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('canceled_by');
            $table->dropColumn(['canceled_at', 'cancel_reason']);
            $table->string('status')->nullable()->change();
            $table->timestampTz('start_time')->nullable()->change();
            $table->timestampTz('end_time')->nullable()->change();
        });

        // unit_id and user_id stay nullable: blocks have neither.
    }
};
