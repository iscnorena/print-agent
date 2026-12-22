<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the bot offers only to some phones before opening it to everybody, and those phones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->json('beta_modules')->nullable()->after('disabled_activities');
        });

        Schema::create('beta_testers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('phone', 10);
            $table->timestamps();
            $table->unique(['business_id', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('beta_testers');
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('beta_modules');
        });
    }
};
