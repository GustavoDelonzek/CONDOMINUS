<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reservations have no timeline: the notice to the resident about a
     * reservation (#16) is the message_logs row that points to it, with its
     * delivery status (#36). Null for every other message.
     */
    public function up(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            $table->foreignUuid('reservation_id')->nullable()->after('condominium_id')
                ->constrained('reservations')->nullOnDelete();
            $table->index(['reservation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('message_logs', function (Blueprint $table) {
            $table->dropIndex(['reservation_id', 'created_at']);
            $table->dropConstrainedForeignId('reservation_id');
        });
    }
};
