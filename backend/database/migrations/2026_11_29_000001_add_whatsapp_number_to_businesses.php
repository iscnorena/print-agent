<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each print shop has its own WhatsApp number. Meta identifies it in every
 * webhook by its phone_number_id, which is how the bot knows the business.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('whatsapp_phone_number_id', 32)->nullable()->unique()->after('custom_domain');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropUnique(['whatsapp_phone_number_id']);
            $table->dropColumn('whatsapp_phone_number_id');
        });
    }
};
