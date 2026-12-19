<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the bot last asked the customer to keep WhatsApp's 24-hour window open for the delivery.
     */
    public function up(): void
    {
        Schema::table('translations', function (Blueprint $table) {
            $table->timestamp('window_asked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('translations', function (Blueprint $table) {
            $table->dropColumn('window_asked_at');
        });
    }
};
