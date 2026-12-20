<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The panel's summary (#32) counts the bot messages of a condominium in
     * a period, and the message list orders them by date. occurrences and
     * reservations already have their composite indexes (#53);
     * bot_conversations has (condominium_id, started_at).
     */
    public function up(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            $table->index(['condominium_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            $table->dropIndex(['condominium_id', 'created_at']);
        });
    }
};
