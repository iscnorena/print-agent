<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The 10-digit WhatsApp number of a person at the shop, for customers who
     * want something the bot cannot do (selling merchandise, special jobs).
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('human_whatsapp', 10)->nullable()->after('whatsapp_phone_number_id');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('human_whatsapp');
        });
    }
};
