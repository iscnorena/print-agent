<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bot's extras (image search, monographs, word searches, crosswords) the
 * superadmin turned off for a shop. Empty: it offers all of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->json('disabled_activities')->nullable()->after('file_retention_days');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->dropColumn('disabled_activities');
        });
    }
};
