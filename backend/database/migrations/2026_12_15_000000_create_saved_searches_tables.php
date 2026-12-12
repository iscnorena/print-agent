<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What customers already asked for, so the same search is answered here
     * instead of on Pixabay, Wikimedia or Wikipedia. Nothing says who asked.
     */
    public function up(): void
    {
        Schema::create('image_searches', function (Blueprint $table) {
            $table->id();
            $table->string('words', 150);
            $table->string('type', 20);
            $table->json('bank_image_ids');
            $table->timestamps();

            $table->unique(['words', 'type']);
        });

        Schema::create('saved_topics', function (Blueprint $table) {
            $table->id();
            $table->string('title')->unique();
            $table->text('url');
            $table->longText('blocks');
            $table->text('image_url')->nullable();
            $table->string('image_credit')->nullable();
            $table->string('image_path')->nullable();
            $table->timestamp('checked_at');
            $table->timestamps();
        });

        Schema::create('saved_topic_queries', function (Blueprint $table) {
            $table->id();
            $table->string('query', 100)->unique();
            $table->foreignId('saved_topic_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_topic_queries');
        Schema::dropIfExists('saved_topics');
        Schema::dropIfExists('image_searches');
    }
};
