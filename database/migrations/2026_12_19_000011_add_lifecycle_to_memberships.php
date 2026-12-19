<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Resident registration (#15): when a link with the unit started and
     * ended (a tenant moving out is deactivated, not deleted), the fixed
     * list of relationships and one active link per person and unit.
     */
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->timestampTz('starts_at')->nullable()->after('is_active');
            $table->timestampTz('ends_at')->nullable()->after('starts_at');
        });

        DB::statement("ALTER TABLE memberships ADD CONSTRAINT memberships_relationship_check CHECK (relationship IS NULL OR relationship IN ('owner', 'tenant', 'dependent'))");

        // One active link per (person, condominium, unit), whatever the role:
        // the panel and the bot pick "the" membership of a person in a unit.
        // Inactive links stay as history, so a tenant who comes back gets a
        // new row. NULLS NOT DISTINCT: unit-less links (syndic, porter) count too.
        DB::statement('DROP INDEX IF EXISTS memberships_unique_active');
        DB::statement('CREATE UNIQUE INDEX memberships_unique_active ON memberships (user_id, condominium_id, unit_id) NULLS NOT DISTINCT WHERE deleted_at IS NULL AND is_active');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS memberships_unique_active');
        DB::statement('CREATE UNIQUE INDEX memberships_unique_active ON memberships (user_id, condominium_id, unit_id, role) NULLS NOT DISTINCT WHERE deleted_at IS NULL');
        DB::statement('ALTER TABLE memberships DROP CONSTRAINT IF EXISTS memberships_relationship_check');

        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn(['starts_at', 'ends_at']);
        });
    }
};
