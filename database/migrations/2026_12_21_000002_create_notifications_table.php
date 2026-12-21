<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Notifications of the panel (FRONTEND#58): Laravel's database
     * notifications table, one row per user and event, with the
     * condominium it is about. The bell lists only the active
     * condominium's, so condominium_id is a column (indexed), not a key
     * inside data.
     */
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->uuidMorphs('notifiable');
            $table->foreignUuid('condominium_id')->nullable()->constrained('condominiums')->cascadeOnDelete();
            $table->jsonb('data');
            $table->timestampTz('read_at')->nullable();
            $table->timestampsTz();

            // The bell: a user's notifications of one condominium, newest first, unread apart.
            $table->index(['notifiable_id', 'condominium_id', 'created_at']);
            $table->index(['notifiable_id', 'condominium_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
