<?php

use App\Services\Bank\BankIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the superadmin needs to look after the bank: what was reviewed,
     * hidden or edited, and a full-text index over images and topics.
     */
    public function up(): void
    {
        Schema::table('bank_images', function (Blueprint $table) {
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('hidden_at')->nullable()->index();
        });

        Schema::table('saved_topics', function (Blueprint $table) {
            // The article's own title: "title" can be edited.
            $table->dropUnique(['title']);
            $table->string('source_title')->nullable()->unique();
            $table->unsignedInteger('times_used')->default(0);
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('hidden_at')->nullable()->index();
        });
        DB::table('saved_topics')->update(['source_title' => DB::raw('title')]);

        Schema::table('image_searches', function (Blueprint $table) {
            $table->string('label', 150)->nullable();
            $table->timestamp('edited_at')->nullable();
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE VIRTUAL TABLE bank_index USING fts5(kind UNINDEXED, item_id UNINDEXED, title, body, prefix='2 3')");
        } else {
            Schema::create('bank_index', function (Blueprint $table) {
                $table->string('kind', 10);
                $table->unsignedBigInteger('item_id');
                $table->text('title');
                $table->longText('body');
                $table->primary(['kind', 'item_id']);
                $table->fullText(['title', 'body']);
            });
        }

        $index = new BankIndex;
        DB::table('bank_images')->orderBy('id')->each(fn (object $image) => $index->put(BankIndex::IMAGE, $image->id, $image->tags, $image->keywords));
        DB::table('saved_topics')->orderBy('id')->each(fn (object $topic) => $index->put(BankIndex::TOPIC, $topic->id, $topic->title, implode(' ', array_column(json_decode($topic->blocks, true) ?? [], 1))));
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_index');
        Schema::table('image_searches', fn (Blueprint $table) => $table->dropColumn(['label', 'edited_at']));
        Schema::table('saved_topics', function (Blueprint $table) {
            $table->dropUnique(['source_title']);
            $table->dropIndex(['hidden_at']);
            $table->dropColumn(['source_title', 'times_used', 'reviewed_at', 'edited_at', 'hidden_at']);
            $table->unique('title');
        });
        Schema::table('bank_images', function (Blueprint $table) {
            $table->dropIndex(['hidden_at']);
            $table->dropColumn(['reviewed_at', 'edited_at', 'hidden_at']);
        });
    }
};
