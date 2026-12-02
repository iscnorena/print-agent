<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Photos keep their size in pixels as seen (upright), to warn when they
     * would print blurry and to study what customers send.
     */
    public function up(): void
    {
        Schema::table('order_files', function (Blueprint $table) {
            $table->unsignedInteger('width')->nullable()->after('page_color_areas');
            $table->unsignedInteger('height')->nullable()->after('width');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_files', function (Blueprint $table) {
            $table->dropColumn(['width', 'height']);
        });
    }
};
