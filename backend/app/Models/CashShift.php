<?php

namespace App\Models;

use App\Enums\CashEntryKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A cashier's shift: from "abrir caja 250" to "corte" and what she counted.
 */
#[Fillable(['business_id', 'cashier_id', 'cashier_name', 'opening_amount', 'opened_at', 'reminded_at', 'counting_at', 'closed_at', 'counted_amount', 'closed_without_count'])]
class CashShift extends Model
{
    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return BelongsTo<Cashier, $this>
     */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(Cashier::class);
    }

    /**
     * @return HasMany<CashEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(CashEntry::class)->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /**
     * Entries of a kind that count (not crossed out with "borrar").
     *
     * @return Collection<int, CashEntry>
     */
    public function counting(CashEntryKind $kind)
    {
        return $this->entries->where('kind', $kind)->whereNull('voided_at')->values();
    }

    public function total(CashEntryKind $kind): float
    {
        return round((float) $this->counting($kind)->sum('amount'), 2);
    }

    /**
     * Sales less refunds: what the shift sold.
     */
    public function netSales(): float
    {
        return round($this->total(CashEntryKind::Sale) - $this->total(CashEntryKind::Refund), 2);
    }

    /**
     * What should be in the drawer: opening cash, plus sales, less refunds and payments.
     */
    public function expected(): float
    {
        return round($this->opening_amount + $this->netSales() - $this->total(CashEntryKind::Payment), 2);
    }

    /**
     * Counted less expected: negative is missing money. Null without a count.
     */
    public function difference(): ?float
    {
        return $this->counted_amount === null ? null : round($this->counted_amount - $this->expected(), 2);
    }

    protected function casts(): array
    {
        return [
            'opening_amount' => 'float',
            'counted_amount' => 'float',
            'opened_at' => 'datetime',
            'reminded_at' => 'datetime',
            'counting_at' => 'datetime',
            'closed_at' => 'datetime',
            'closed_without_count' => 'boolean',
        ];
    }
}
