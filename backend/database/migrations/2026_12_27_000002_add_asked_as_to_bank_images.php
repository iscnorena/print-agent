<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How customers ask for a school sheet ("plato del bien comer"), one way per line.
     * An image with this goes before any search. Null: an image like the others.
     */
    public function up(): void
    {
        Schema::table('bank_images', function (Blueprint $table) {
            $table->text('asked_as')->nullable()->after('keywords');
        });
    }

    public function down(): void
    {
        Schema::table('bank_images', function (Blueprint $table) {
            $table->dropColumn('asked_as');
        });
    }
};
