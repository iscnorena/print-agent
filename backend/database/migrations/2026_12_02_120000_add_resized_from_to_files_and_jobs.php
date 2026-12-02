<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Page size a document had before it was fitted to letter: a4, oficio or otra.
     */
    public function up(): void
    {
        foreach (['order_files', 'print_jobs'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('resized_from', 10)->nullable()->after('page_color_areas');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['order_files', 'print_jobs'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('resized_from');
            });
        }
    }
};
