<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mercado Pago orders: the order behind each link, when the link expires, the fee it charged,
     * and what happened to each charge, to clear up doubts.
     */
    public function up(): void
    {
        foreach (['translations', 'logo_orders'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('payment_order_id', 60)->nullable();
                $table->timestamp('payment_link_expires_at')->nullable();
                $table->decimal('payment_fee', 8, 2)->nullable();
            });
        }

        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->morphs('payable');
            $table->string('event', 30);
            $table->string('order_id', 60)->nullable();
            $table->decimal('amount', 10, 2)->nullable();
            $table->json('detail')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_events');
        foreach (['translations', 'logo_orders'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn(['payment_order_id', 'payment_link_expires_at', 'payment_fee']);
            });
        }
    }
};
