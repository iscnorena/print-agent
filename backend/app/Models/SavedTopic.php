<?php

namespace App\Models;

use App\Services\Topics\TopicArticle;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * A Wikipedia article kept with its picture, to make its sheet again without asking Wikipedia.
 */
#[Fillable(['title', 'url', 'blocks', 'image_url', 'image_credit', 'image_path', 'checked_at'])]
class SavedTopic extends Model
{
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

        return new TopicArticle($this->title, $this->url, $this->blocks, $hasPicture ? $this->image_url : null, $hasPicture ? $this->image_credit : null);
    }

    public function picture(): ?string
    {
        return $this->image_path === null ? null : Storage::disk(config('printing.disk'))->get($this->image_path);
    }

    protected function casts(): array
    {
        return ['blocks' => 'array', 'checked_at' => 'datetime'];
    }
}
