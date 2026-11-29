<?php

namespace App\Models;

use App\Enums\OrderFileKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One file the customer sent, stored as received.
 */
#[Fillable(['kind', 'original_name', 'mime', 'size_bytes', 'path', 'wa_media_id', 'pages', 'page_color_areas'])]
class OrderFile extends Model
{
    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => OrderFileKind::class,
            'pages' => 'integer',
            'page_color_areas' => 'array',
        ];
    }
}
