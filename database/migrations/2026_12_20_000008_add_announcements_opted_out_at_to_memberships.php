<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "SAIR" in reply to an announcement (#17): the person gets no more
     * announcements from this condominium. Set on all their links here;
     * the bot and the notices about their requests go on as before.
     */
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->timestampTz('announcements_opted_out_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn('announcements_opted_out_at');
        });
    }
};
