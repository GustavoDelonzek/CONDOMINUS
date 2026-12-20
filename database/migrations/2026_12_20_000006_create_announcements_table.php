<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Announcements of the syndic on WhatsApp (#17): a title and a text for
     * every resident of the condominium or of one block. Sent gradually to
     * each person (announcement_recipients).
     */
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('condominium_id')->constrained('condominiums')->cascadeOnDelete();
            $table->foreignUuid('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 120);
            $table->text('body');
            // all | block
            $table->string('audience');
            // Blocks soft-delete: the FK of a sent announcement stays.
            $table->foreignUuid('block_id')->nullable()->constrained('blocks')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['condominium_id', 'created_at']);
        });

        DB::statement("ALTER TABLE announcements ADD CONSTRAINT announcements_audience_valid CHECK (audience IN ('all', 'block'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
