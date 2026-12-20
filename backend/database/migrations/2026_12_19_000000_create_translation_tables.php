<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * English to Spanish translations: ordered at any shop, translated and charged by the
     * shop whose bot serves it, printed where the customer asked.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('offers_translation')->default(false);
            $table->decimal('price_translation', 8, 2)->default(1);
        });
        DB::table('businesses')->where('subdomain', 'gabbana')->update(['offers_translation' => true]);

        Schema::create('translations', function (Blueprint $table) {
            $table->id();
            // Where the customer ordered it and will print it.
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            // Who translates it and gets the money.
            $table->foreignId('provider_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('folio', 30)->nullable()->index();
            $table->string('status', 20)->index();
            $table->decimal('page_price', 8, 2);
            $table->decimal('total', 10, 2)->default(0);
            $table->timestamp('last_file_at')->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->string('payment_link', 500)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('paid_via', 20)->nullable();
            $table->string('payment_reference', 60)->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('files_deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('translation_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('translation_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('path');
            $table->unsignedInteger('pages');
            $table->string('wa_media_id')->nullable()->unique();
            $table->string('result_path')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_files');
        Schema::dropIfExists('translations');
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['offers_translation', 'price_translation']);
        });
    }
};
