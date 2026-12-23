<?php

namespace App\Models;

use App\Enums\Channel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shop printed (or a customer chose) a bank image, and what they were
 * searching: counted for the rotation and to show the most chosen first.
 */
#[Fillable(['bank_image_id', 'business_id', 'channel', 'words', 'query'])]
class BankImageUse extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<BankImage, $this>
     */
    public function bankImage(): BelongsTo
    {
        return $this->belongsTo(BankImage::class);
    }

    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
        ];
    }
}
