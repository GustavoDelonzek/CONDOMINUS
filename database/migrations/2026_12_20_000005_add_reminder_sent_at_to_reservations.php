<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reminder of a reservation on the day before (#89): when it was
     * queued. Set before the message is queued, by an update that only
     * matches a row still without it, so a second run (or two runs at
     * once) never reminds twice.
     */
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->timestampTz('reminder_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn('reminder_sent_at');
        });
    }
};
