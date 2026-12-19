<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('unit_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('condominium_id')->constrained('condominiums')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('role'); // company_admin, syndic, resident, porter, landlord
            // Vínculo com a unidade: owner, tenant, dependent (#15). Nulo para papéis sem unidade.
            $table->string('relationship')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletesTz();
            $table->timestampsTz();
        });

        // Um vínculo vivo por (usuário, condomínio, unidade, papel). NULLS NOT DISTINCT
        // faz o síndico (unit_id nulo) também contar como duplicado (Postgres 15+).
        DB::statement('CREATE UNIQUE INDEX memberships_unique_active ON memberships (user_id, condominium_id, unit_id, role) NULLS NOT DISTINCT WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};
