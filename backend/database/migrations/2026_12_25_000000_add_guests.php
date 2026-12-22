<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A bot can be only for guests: people the counter registers, who unlock it with their code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('guests_only')->default(false)->after('beta_modules');
        });

        Schema::create('guests', function (Blueprint $table) {
            $table->id();
            // The shop that registered them: where they pick up.
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('country', 3)->default('52');
            $table->string('phone', 10);
            $table->string('code', 16);
            $table->timestamp('code_expires_at');
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'country', 'phone']);
            $table->index(['country', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guests');
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('guests_only');
        });
    }
};
