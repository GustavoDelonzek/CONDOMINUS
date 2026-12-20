<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A porter registers occurrences of the entrance or a common area, with
     * no unit (#90). The foreign key to units stays as it is.
     */
    public function up(): void
    {
        Schema::table('occurrences', function (Blueprint $table) {
            $table->uuid('unit_id')->nullable()->change();
        });
    }

    /**
     * Fails while a porter's occurrence exists: deleting them to roll back
     * would lose data.
     */
    public function down(): void
    {
        Schema::table('occurrences', function (Blueprint $table) {
            $table->uuid('unit_id')->nullable(false)->change();
        });
    }
};
