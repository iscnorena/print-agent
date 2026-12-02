<?php

namespace App\Models;

use App\Enums\OrderFileKind;
use App\Enums\PaperSize;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One file the customer sent, stored as received (Word and the like, and pages that are not letter, also as the PDF that prints).
 */
#[Fillable(['kind', 'original_name', 'mime', 'size_bytes', 'path', 'pdf_path', 'wa_media_id', 'pages', 'page_color_areas', 'resized_from', 'width', 'height'])]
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
     * The PDF that prints: the file itself, or its conversion (Word and the like, or fitted to letter).
     */
    public function printablePath(): string
    {
        return $this->pdf_path ?? $this->path;
    }

    /**
     * PDFs and converted documents: printed page by page (photos go N per sheet).
     */
    public function isPaged(): bool
    {
        return $this->kind !== OrderFileKind::Image;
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
            'resized_from' => PaperSize::class,
            'width' => 'integer',
            'height' => 'integer',
        ];
    }
}
