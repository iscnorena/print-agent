<?php

namespace App\Models;

use App\Services\Bank\BankIndex;
use App\Services\Topics\TopicArticle;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * A Wikipedia article kept with its picture, to make its sheet again without asking Wikipedia.
 */
#[Fillable(['title', 'source_title', 'url', 'blocks', 'image_url', 'image_credit', 'image_path', 'reviewed_at', 'edited_at', 'hidden_at'])]
class SavedTopic extends Model
{
    /**
     * Address of its picture for the superadmin; it changes with the picture, so browsers can keep it.
     */
    public function adminUrl(string $size): string
    {
        return route('admin.bank.topics.picture', [$this, $size, 'v' => $this->updated_at?->timestamp]);
    }

    protected static function booted(): void
    {
        static::saved(function (self $topic): void {
            if ($topic->wasRecentlyCreated || $topic->wasChanged(['title', 'blocks'])) {
                app(BankIndex::class)->put(BankIndex::TOPIC, $topic->id, $topic->title, implode(' ', array_column($topic->blocks, 1)));
            }
        });
        static::deleted(fn (self $topic) => app(BankIndex::class)->remove(BankIndex::TOPIC, $topic->id));
    }

    /**
     * The ways customers have asked for it.
     *
     * @return HasMany<SavedTopicQuery, $this>
     */
    public function queries(): HasMany
    {
        return $this->hasMany(SavedTopicQuery::class);
    }

    public function article(): TopicArticle
    {
        // Without the picture its credit does not go either.
        $hasPicture = $this->image_path !== null;

        return new TopicArticle($this->title, $this->url, $this->blocks, $hasPicture ? $this->image_url : null, $hasPicture ? $this->image_credit : null, $this->edited_at !== null);
    }

    public function picture(): ?string
    {
        return $this->image_path === null ? null : Storage::disk(config('printing.disk'))->get($this->image_path);
    }

    protected function casts(): array
    {
        return ['blocks' => 'array', 'reviewed_at' => 'datetime', 'edited_at' => 'datetime', 'hidden_at' => 'datetime'];
    }
}
