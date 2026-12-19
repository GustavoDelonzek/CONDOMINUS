<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Panel listings filter and count on the server (#53): always by
     * condominium, often by status, ordered by age (occurrences) or by day
     * (reservations). The protocol search uses unique(condominium_id, number).
     */
    public function up(): void
    {
        Schema::table('occurrences', function (Blueprint $table) {
            $table->index(['condominium_id', 'status', 'created_at']);
            $table->index(['condominium_id', 'created_at']);
            $table->index(['condominium_id', 'category']);
            $table->index('unit_id');
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->index(['condominium_id', 'status', 'start_time']);
            $table->index(['condominium_id', 'start_time']);
            $table->index(['condominium_id', 'common_area_id', 'start_time']);
            $table->index('unit_id');
        });
    }

    public function down(): void
    {
        Schema::table('occurrences', function (Blueprint $table) {
            $table->dropIndex(['condominium_id', 'status', 'created_at']);
            $table->dropIndex(['condominium_id', 'created_at']);
            $table->dropIndex(['condominium_id', 'category']);
            $table->dropIndex(['unit_id']);
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->dropIndex(['condominium_id', 'status', 'start_time']);
            $table->dropIndex(['condominium_id', 'start_time']);
            $table->dropIndex(['condominium_id', 'common_area_id', 'start_time']);
            $table->dropIndex(['unit_id']);
        });
    }
};
