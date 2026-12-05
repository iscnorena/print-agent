<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a side printed on oficio paper costs over the same side on letter.
     */
    public function up(): void
    {
        Schema::table('businesses', fn (Blueprint $table) => $table->decimal('price_oficio_extra', 8, 2)->default(1)->after('price_color_full'));
    }

    public function down(): void
    {
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn('price_oficio_extra'));
    }
};
