<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the counter needs for WhatsApp orders: charging (with an adjusted
 * price), reprints with their reason, and deleting files after a while while
 * keeping the order's details for statistics.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            // Days the customers' files are kept; the order's details stay for statistics.
            $table->unsignedSmallInteger('file_retention_days')->default(7);
        });

        Schema::table('orders', function (Blueprint $table) {
            // What the counter actually charged, when it differs from the quote.
            $table->decimal('charged_total', 10, 2)->nullable()->after('total');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('files_deleted_at')->nullable();
        });

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->foreignId('reprint_of_id')->nullable()->after('order_id')->constrained('print_jobs')->nullOnDelete();
            $table->string('reprint_reason', 30)->nullable()->after('reprint_of_id');
            $table->foreignId('reprinted_by')->nullable()->after('reprint_reason')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('print_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reprinted_by');
            $table->dropColumn('reprint_reason');
            $table->dropConstrainedForeignId('reprint_of_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['charged_total', 'paid_at', 'files_deleted_at']);
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('file_retention_days');
        });
    }
};
