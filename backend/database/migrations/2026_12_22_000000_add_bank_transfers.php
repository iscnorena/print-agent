<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payments by bank transfer: the account of each business, and the receipt the customer sends
     * for a person to check against the bank.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('transfer_bank', 40)->nullable();
            $table->string('transfer_clabe', 18)->nullable();
            $table->string('transfer_holder', 80)->nullable();
        });

        foreach (['translations', 'logo_orders'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('receipt_path')->nullable();
                $table->string('receipt_media_id', 100)->nullable();
                $table->timestamp('receipt_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn(['transfer_bank', 'transfer_clabe', 'transfer_holder']));
        foreach (['translations', 'logo_orders'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->dropColumn(['receipt_path', 'receipt_media_id', 'receipt_at']));
        }
    }
};
