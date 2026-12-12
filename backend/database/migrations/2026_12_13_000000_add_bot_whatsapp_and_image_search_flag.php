<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The bot's 10-digit WhatsApp number, printed on what the bot makes, and which
     * photos of an order came from the image search (the customer's never get the legend).
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('bot_whatsapp', 10)->nullable()->after('whatsapp_phone_number_id');
        });
        Schema::table('order_files', function (Blueprint $table) {
            $table->boolean('from_image_search')->default(false)->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('order_files', function (Blueprint $table) {
            $table->dropColumn('from_image_search');
        });
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('bot_whatsapp');
        });
    }
};
