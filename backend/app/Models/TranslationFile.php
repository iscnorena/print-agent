<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One document to translate, and its translation as a PDF once uploaded.
 */
#[Fillable(['translation_id', 'name', 'path', 'pages', 'wa_media_id', 'result_path'])]
class TranslationFile extends Model
{
    /**
     * "Manual de usuario (español).pdf".
     */
    public function resultName(): string
    {
        return pathinfo($this->name, PATHINFO_FILENAME).' (español).pdf';
    }

    public function pagesText(): string
    {
        return Translation::countPages($this->pages);
    }

    /**
     * @return BelongsTo<Translation, $this>
     */
    public function translation(): BelongsTo
    {
        return $this->belongsTo(Translation::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['pages' => 'integer'];
    }
}
