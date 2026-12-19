<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Last protocol number handed out per condominium and kind (#35).
     * See App\Support\ProtocolNumber::next().
     */
    public function up(): void
    {
        Schema::create('protocol_counters', function (Blueprint $table) {
            $table->foreignUuid('condominium_id')->constrained('condominiums')->cascadeOnDelete();
            $table->string('kind', 2); // OC, RS
            $table->unsignedInteger('last_number');

            $table->primary(['condominium_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('protocol_counters');
    }
};
