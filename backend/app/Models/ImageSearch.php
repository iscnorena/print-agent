<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The images a search showed, all of them in the bank.
 */
#[Fillable(['words', 'type', 'bank_image_ids'])]
class ImageSearch extends Model
{
    protected function casts(): array
    {
        return ['bank_image_ids' => 'array'];
    }
}
