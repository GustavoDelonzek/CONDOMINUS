<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The syndic is told on WhatsApp of every new occurrence (#51), unless
     * this is turned off for their membership. Ignored for other roles.
     */
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->boolean('notify_new_occurrences')->default(true)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn('notify_new_occurrences');
        });
    }
};
