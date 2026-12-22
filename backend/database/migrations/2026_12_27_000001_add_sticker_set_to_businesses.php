<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The stickers the shop's bot sends. Null: none.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('sticker_set', 40)->nullable()->after('bot_name');
        });

        DB::table('businesses')->where('subdomain', 'gabbana')->update(['sticker_set' => 'gabbana']);
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('sticker_set');
        });
    }
};
