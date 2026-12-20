<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Animated logos: an order keeps the customer's logo, and each video made from it
     * (the watermarked samples and the final one) is a render a worker picks up.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('offers_logo')->default(false);
            $table->decimal('price_logo', 8, 2)->default(500);
        });

        Schema::create('logo_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            // The shop whose bot sold it: it charges and delivers.
            $table->foreignId('provider_id')->constrained('businesses')->cascadeOnDelete();
            // Null for one created from the console.
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->index();
            $table->string('folio', 30)->nullable()->index();
            $table->string('logo_name')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('logo_mime', 40)->nullable();
            // The one the customer wants.
            $table->string('animation', 20)->nullable();
            // The price the customer was told.
            $table->decimal('price', 8, 2)->nullable();
            $table->string('payment_link', 500)->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('paid_via', 20)->nullable();
            $table->string('payment_reference', 40)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('files_deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('logo_renders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('logo_order_id')->constrained()->cascadeOnDelete();
            $table->string('animation', 20);
            $table->boolean('is_final')->default(false);
            $table->string('background', 7)->nullable();
            $table->string('status', 20)->index();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('taken_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            // When the customer learned how it went.
            $table->timestamp('told_at')->nullable();
            $table->string('video_path')->nullable();
            // Only the paid one has it.
            $table->string('vertical_path')->nullable();
            // For the customer when the logo is no good; for the shop when a person has to look.
            $table->string('message', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('logo_renders');
        Schema::dropIfExists('logo_orders');
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['offers_logo', 'price_logo']);
        });
    }
};
