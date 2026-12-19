<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('full_name')->nullable();
            // Morador que usa só o WhatsApp não tem e-mail nem senha (#15).
            $table->string('email')->nullable()->unique();
            $table->timestampTz('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->string('phone_number')->unique();
            // JID do WhatsApp gravado no primeiro contato (#38).
            $table->string('wa_jid')->nullable()->unique();
            $table->string('chat_lid')->nullable();
            $table->string('photo_url')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->rememberToken();
            $table->softDeletesTz();
            $table->timestampsTz();

            $table->index(['id', 'full_name', 'phone_number']);
        });

        // Only E.164 gets in: "+" and 8 to 15 digits (#38). Normalization
        // happens in App\Support\Phone; this is the last line of defense.
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_phone_number_e164 CHECK (phone_number ~ '^\\+[1-9][0-9]{7,14}$')");

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestampTz('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions password_reset_tokens users');
    }
};
