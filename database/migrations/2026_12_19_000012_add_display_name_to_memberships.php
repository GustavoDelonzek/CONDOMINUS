<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The name a condominium gives to a person (#15). The User is global:
     * the syndic of one condominium sees and edits the name typed there,
     * not the one that came from another condominium.
     */
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->string('display_name')->nullable()->after('relationship');
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn('display_name');
        });
    }
};
