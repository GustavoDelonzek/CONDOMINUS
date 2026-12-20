<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One person an announcement goes to (#17), once even with several
     * units. No phone here: the panel shows the person's current one,
     * masked. The message itself is in message_logs (message_log_id), whose
     * status tells whether the provider took it.
     */
    public function up(): void
    {
        Schema::create('announcement_recipients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            // pending | sent | failed | opted_out
            $table->string('status')->default('pending');
            // Why it was not sent (failed), a short code; never a message text.
            $table->string('error')->nullable();
            // Pruned logs (#6) leave the row without it.
            $table->foreignUuid('message_log_id')->nullable()->constrained('message_logs')->nullOnDelete();
            // Whether the message asked "Responda 1" (the bot waits for it).
            $table->boolean('confirmation_requested')->default(false);
            // A person in the middle of a task in the bot is written to later.
            $table->timestampTz('first_attempt_at')->nullable();
            $table->timestampTz('deferred_until')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['announcement_id', 'user_id']);
            $table->index(['status', 'deferred_until']);
            $table->index('user_id');
        });

        DB::statement("ALTER TABLE announcement_recipients ADD CONSTRAINT announcement_recipients_status_valid CHECK (status IN ('pending', 'sent', 'failed', 'opted_out'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_recipients');
    }
};
