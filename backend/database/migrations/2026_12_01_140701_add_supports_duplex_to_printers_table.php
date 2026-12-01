<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a printer prints both sides by itself. Off by default: many ink
     * tank printers (e.g. Epson L3250) only print one side.
     */
    public function up(): void
    {
        Schema::table('printers', function (Blueprint $table) {
            $table->boolean('supports_duplex')->default(false)->after('supports_color');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('printers', function (Blueprint $table) {
            $table->dropColumn('supports_duplex');
        });
    }
};
