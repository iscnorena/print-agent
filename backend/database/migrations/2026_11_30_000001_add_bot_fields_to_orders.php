<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the WhatsApp bot needs to quote an order: each print shop's prices,
 * the customer's answers, the analysed pages and the jobs the order becomes.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            // Per printed side on regular paper.
            $table->decimal('price_bw', 8, 2)->default(1);
            $table->decimal('price_color_half', 8, 2)->default(5);
            $table->decimal('price_color_full', 8, 2)->default(7);
            // Second line of the preview watermark; the business name when empty.
            $table->string('watermark_text', 40)->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('folio')->nullable()->unique()->after('customer_id');
            $table->string('step', 30)->nullable()->after('status');
            $table->unsignedTinyInteger('images_per_sheet')->nullable();
            $table->boolean('color')->nullable();
            $table->unsignedSmallInteger('copies')->nullable();
            $table->string('paper_note', 60)->nullable();
            $table->string('images_pdf_path')->nullable();
            $table->text('images_pdf_areas')->nullable();
            $table->decimal('total', 10, 2)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            // Follow-up of unanswered orders, counted from the customer's last message.
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->index(['status', 'last_message_at']);
        });

        Schema::table('order_files', function (Blueprint $table) {
            $table->unsignedInteger('pages')->nullable();
            // Share of each page that has color, 0 to 1.
            $table->text('page_color_areas')->nullable();
        });

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->foreignId('order_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('print_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_id');
        });

        Schema::table('order_files', function (Blueprint $table) {
            $table->dropColumn(['pages', 'page_color_areas']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['folio']);
            $table->dropIndex(['status', 'last_message_at']);
            $table->dropColumn([
                'folio', 'step', 'images_per_sheet', 'color', 'copies', 'paper_note',
                'images_pdf_path', 'images_pdf_areas', 'total', 'confirmed_at', 'cancelled_at',
                'last_message_at', 'reminded_at', 'abandoned_at',
            ]);
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['price_bw', 'price_color_half', 'price_color_full', 'watermark_text']);
        });
    }
};
