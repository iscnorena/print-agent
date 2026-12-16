<?php

namespace App\Models;

use App\Enums\CashEntryKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['cash_shift_id', 'kind', 'amount', 'note', 'voided_at'])]
class CashEntry extends Model
{
    /**
     * @return BelongsTo<CashShift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashShift::class, 'cash_shift_id');
    }

    protected function casts(): array
    {
        return [
            'kind' => CashEntryKind::class,
            'amount' => 'float',
            'voided_at' => 'datetime',
        ];
    }
}
