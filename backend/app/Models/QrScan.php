<?php

namespace App\Models;

use App\Enums\QrSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One time a printed QR was opened. Nothing about the person or the phone.
 */
#[Fillable(['business_id', 'source'])]
class QrScan extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['source' => QrSource::class];
    }
}
