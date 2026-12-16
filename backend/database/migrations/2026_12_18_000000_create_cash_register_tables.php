<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quick sales sent by the cashiers through the bot: who they are, their shifts
     * (opening cash, count at the end) and each sale, payment or refund.
     */
    public function up(): void
    {
        Schema::create('cashiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // 10 digits; a number is a cashier of one shop only.
            $table->string('phone', 10)->unique();
            $table->timestamps();
        });

        Schema::create('cash_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cashier_id')->nullable()->constrained()->nullOnDelete();
            // Kept for the reports even if the cashier is removed later.
            $table->string('cashier_name', 60);
            $table->decimal('opening_amount', 10, 2);
            $table->timestamp('opened_at');
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->decimal('counted_amount', 10, 2)->nullable();
            // Closed by the system at the end of the day, without a count: it should not happen.
            $table->boolean('closed_without_count')->default(false);
            $table->timestamps();
            $table->index(['business_id', 'opened_at']);
        });

        Schema::create('cash_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_shift_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->decimal('amount', 10, 2);
            $table->string('note', 60)->nullable();
            // "borrar": the sale stays on record, crossed out.
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_entries');
        Schema::dropIfExists('cash_shifts');
        Schema::dropIfExists('cashiers');
    }
};
