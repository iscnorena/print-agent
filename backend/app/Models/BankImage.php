<?php

namespace App\Models;

use App\Services\Bank\BankIndex;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A free image kept in the bank: the file, a small copy to show, what it shows
 * (tags and the words it was found with) and who made it.
 */
#[Fillable(['source', 'source_id', 'kind', 'path', 'thumb_path', 'width', 'height', 'tags', 'keywords', 'asked_as', 'author', 'page_url', 'reviewed_at', 'edited_at', 'hidden_at'])]
class BankImage extends Model
{
    /**
     * Address of the file for the superadmin; it changes with the file, so browsers can keep it.
     */
    public function adminUrl(string $size): string
    {
        return route('admin.bank.images.file', [$this, $size, 'v' => $this->updated_at?->timestamp]);
    }

    protected static function booted(): void
    {
        static::saved(function (self $image): void {
            if ($image->wasRecentlyCreated || $image->wasChanged(['tags', 'keywords'])) {
                app(BankIndex::class)->put(BankIndex::IMAGE, $image->id, $image->tags, $image->keywords);
            }
        });
        static::deleted(fn (self $image) => app(BankIndex::class)->remove(BankIndex::IMAGE, $image->id));
    }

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
            'reviewed_at' => 'datetime',
            'edited_at' => 'datetime',
            'hidden_at' => 'datetime',
        ];
    }
}
