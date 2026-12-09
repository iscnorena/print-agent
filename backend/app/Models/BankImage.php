<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A free image kept in the bank: the file, a small copy to show, what it shows
 * (tags and the words it was found with) and who made it.
 */
#[Fillable(['source', 'source_id', 'kind', 'path', 'thumb_path', 'width', 'height', 'tags', 'keywords', 'author', 'page_url'])]
class BankImage extends Model
{
    /**
     * Each time a shop printed it.
     *
     * @return HasMany<BankImageUse, $this>
     */
    public function uses(): HasMany
    {
        return $this->hasMany(BankImageUse::class);
    }

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
        ];
    }
}
