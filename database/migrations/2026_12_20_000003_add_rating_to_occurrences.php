<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rating of the service when an occurrence is resolved (#29): "Seu
     * problema foi resolvido? 1-Sim 2-Não" and, after "sim", a score from
     * 1 to 5 with an optional comment. rating_requested_at is when the bot
     * asked (the base of the response rate); resolution_confirmed is the
     * answer to the first question (false: the resident reopened it).
     */
    public function up(): void
    {
        Schema::table('occurrences', function (Blueprint $table) {
            $table->timestampTz('rating_requested_at')->nullable();
            $table->boolean('resolution_confirmed')->nullable();
            $table->smallInteger('rating')->nullable();
            $table->text('rating_comment')->nullable();
            $table->timestampTz('rated_at')->nullable();
        });

        DB::statement('ALTER TABLE occurrences ADD CONSTRAINT occurrences_rating_range CHECK (rating IS NULL OR rating BETWEEN 1 AND 5)');
        DB::statement('ALTER TABLE occurrences ADD CONSTRAINT occurrences_rated_with_date CHECK ((rating IS NULL) = (rated_at IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE occurrences DROP CONSTRAINT IF EXISTS occurrences_rated_with_date');
        DB::statement('ALTER TABLE occurrences DROP CONSTRAINT IF EXISTS occurrences_rating_range');

        Schema::table('occurrences', function (Blueprint $table) {
            $table->dropColumn(['rating_requested_at', 'resolution_confirmed', 'rating', 'rating_comment', 'rated_at']);
        });
    }
};
