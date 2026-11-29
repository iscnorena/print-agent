<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An order groups the files a customer sends in a row (WhatsApp today), so
 * they get one set of questions, one total and one folio.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained();
            $table->foreignId('location_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->string('channel');
            $table->string('status')->default('collecting');
            $table->timestamp('last_file_at')->nullable();
            $table->timestamp('summarized_at')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'status']);
        });

        Schema::create('order_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->string('original_name')->nullable();
            $table->string('mime', 100);
            $table->unsignedInteger('size_bytes');
            $table->string('path');
            $table->string('wa_media_id')->nullable()->unique();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_files');
        Schema::dropIfExists('orders');
    }
};
