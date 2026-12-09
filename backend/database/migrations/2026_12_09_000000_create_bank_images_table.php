<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The image bank: free images already downloaded (from Pixabay, for now),
     * shared by every shop so a search is answered here before asking outside.
     * Each time a shop prints one it is noted, so the least used come first.
     */
    public function up(): void
    {
        Schema::create('bank_images', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20);
            $table->string('source_id', 50);
            $table->string('kind', 20);
            $table->string('path');
            $table->string('thumb_path');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->text('tags');
            $table->text('keywords');
            $table->string('author')->nullable();
            $table->string('page_url')->nullable();
            $table->timestamps();

            $table->unique(['source', 'source_id']);
        });

        Schema::create('bank_image_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_image_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_image_uses');
        Schema::dropIfExists('bank_images');
    }
};
