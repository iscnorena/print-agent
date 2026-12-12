<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['query', 'saved_topic_id'])]
class SavedTopicQuery extends Model
{
    /**
     * @return BelongsTo<SavedTopic, $this>
     */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(SavedTopic::class, 'saved_topic_id');
    }
}
