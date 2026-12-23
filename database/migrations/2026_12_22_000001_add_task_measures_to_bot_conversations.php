<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where the task starts inside its conversation (#98), and when what
     * the resident came for was delivered (#99). Null in the tasks older
     * than this: the export leaves their time blank instead of guessing.
     */
    public function up(): void
    {
        Schema::table('bot_conversations', function (Blueprint $table) {
            $table->timestampTz('flow_started_at')->nullable();
            // Messages and mistakes from before the task was chosen.
            $table->unsignedInteger('flow_message_offset')->default(0);
            $table->unsignedInteger('flow_invalid_offset')->default(0);
            $table->timestampTz('goal_reached_at')->nullable();
            // message_count and invalid_input_count at that moment; cleared
            // when the task ended later, with something else done.
            $table->unsignedInteger('goal_message_count')->nullable();
            $table->unsignedInteger('goal_invalid_count')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bot_conversations', function (Blueprint $table) {
            $table->dropColumn(['flow_started_at', 'flow_message_offset', 'flow_invalid_offset', 'goal_reached_at', 'goal_message_count', 'goal_invalid_count']);
        });
    }
};
