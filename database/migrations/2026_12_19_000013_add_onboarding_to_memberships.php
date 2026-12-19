<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Resident onboarding in the bot (#44, #6). On first contact the
     * resident confirms the unit before the bot uses any name
     * (unit_confirmed_at); "não" marks the link as disputed for the syndic
     * to check (unit_disputed_at). Then the privacy notice: the date and
     * the version of the notice the resident acknowledged. This is
     * acknowledgment (LGPD art. 9), not consent: the legal basis is the
     * condominium's administration (art. 7 V and IX).
     */
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->timestampTz('unit_confirmed_at')->nullable()->after('ends_at');
            $table->timestampTz('unit_disputed_at')->nullable()->after('unit_confirmed_at');
            $table->timestampTz('privacy_notice_ack_at')->nullable()->after('unit_disputed_at');
            $table->string('privacy_notice_version', 32)->nullable()->after('privacy_notice_ack_at');
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn(['unit_confirmed_at', 'unit_disputed_at', 'privacy_notice_ack_at', 'privacy_notice_version']);
        });
    }
};
