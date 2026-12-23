<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What was being searched each time an image was chosen: the most chosen one
     * for a search goes first. Also when the superadmin said that an image chosen
     * many times is not a school sheet.
     */
    public function up(): void
    {
        Schema::table('bank_image_uses', function (Blueprint $table) {
            $table->string('words', 150)->nullable()->after('channel')->index();
            $table->string('query', 150)->nullable()->after('words');
        });
        Schema::table('bank_images', function (Blueprint $table) {
            $table->timestamp('not_sheet_at')->nullable()->after('asked_as');
        });
    }

    public function down(): void
    {
        Schema::table('bank_image_uses', function (Blueprint $table) {
            $table->dropIndex(['words']);
        });
        Schema::table('bank_image_uses', function (Blueprint $table) {
            $table->dropColumn(['words', 'query']);
        });
        Schema::table('bank_images', function (Blueprint $table) {
            $table->dropColumn('not_sheet_at');
        });
    }
};
