<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the shop's bot calls itself. Null: "el asistente de" the shop.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('bot_name', 30)->nullable()->after('bot_whatsapp');
        });

        DB::table('businesses')->where('subdomain', 'gabbana')->update(['bot_name' => 'Gabbana Bot']);
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('bot_name');
        });
    }
};
