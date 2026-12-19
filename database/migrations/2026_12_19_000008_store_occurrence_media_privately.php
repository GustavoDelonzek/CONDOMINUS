<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photos of occurrences sent on WhatsApp (#11): the file lives on the
 * private disk, so the row keeps its path there (not a public URL), the
 * MIME type it is served with, its size and the WhatsApp message it came
 * from, which keeps a retried download from storing it twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('occurrence_media', function (Blueprint $table) {
            $table->renameColumn('media_url', 'path');
        });

        Schema::table('occurrence_media', function (Blueprint $table) {
            $table->string('mime_type', 100)->nullable()->after('media_type');
            $table->unsignedInteger('size_bytes')->nullable()->after('mime_type');
            $table->string('provider_message_id')->nullable()->unique()->after('size_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('occurrence_media', function (Blueprint $table) {
            $table->dropUnique(['provider_message_id']);
            $table->dropColumn(['mime_type', 'size_bytes', 'provider_message_id']);
        });

        Schema::table('occurrence_media', function (Blueprint $table) {
            $table->renameColumn('path', 'media_url');
        });
    }
};
