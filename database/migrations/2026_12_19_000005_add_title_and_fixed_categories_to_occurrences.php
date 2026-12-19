<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Categories become a fixed list and the title its own column (#40).
     * Rows from before (category "WhatsApp") become "other". Open bot
     * conversations in the old occurrence flow (with a title step) end as
     * abandoned, as the sweep would do: their answers do not fit the new
     * steps, and "occurrence_title" is no longer a state.
     */
    public function up(): void
    {
        Schema::table('occurrences', function (Blueprint $table) {
            $table->string('title', 120)->nullable()->after('category');
        });

        // The values of App\Enums\OccurrenceCategory, written out: the
        // migration must not change if the enum does.
        $values = ['maintenance', 'cleaning', 'noise', 'security', 'leak', 'common_areas', 'service', 'other'];

        DB::table('occurrences')->whereNotIn('category', $values)->update(['category' => 'other']);

        $list = implode(', ', array_map(fn ($value) => "'{$value}'", $values));
        DB::statement("ALTER TABLE occurrences ADD CONSTRAINT occurrences_category_check CHECK (category IN ({$list}))");

        DB::table('bot_conversations')
            ->whereNull('ended_at')
            ->where('flow', 'occurrence')
            ->update(['outcome' => 'abandoned', 'ended_at' => now(), 'updated_at' => now()]);

        // Ended conversations keep their last state; one no longer in BotState
        // would fail to load, so it points to the step that replaced it.
        DB::table('bot_conversations')
            ->where('state', 'occurrence_title')
            ->update(['state' => 'occurrence_category']);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE occurrences DROP CONSTRAINT occurrences_category_check');

        Schema::table('occurrences', function (Blueprint $table) {
            $table->dropColumn('title');
        });
    }
};
