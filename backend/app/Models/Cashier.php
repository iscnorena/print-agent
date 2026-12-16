<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Someone who sends the shop's quick sales to the bot from their own WhatsApp.
 */
#[Fillable(['business_id', 'name', 'phone'])]
class Cashier extends Model
{
    /**
     * The cashier writing to a bot: of its own shop or of a shop it serves.
     */
    public static function writingTo(Business $bot, string $waId): ?self
    {
        $phone = Customer::normalizePhone($waId);
        if ($phone === null) {
            return null;
        }

        return self::query()
            ->where('phone', $phone)
            ->whereHas('business', fn ($query) => $query->where('is_active', true)
                ->where(fn ($query) => $query->whereKey($bot->id)->orWhere('host_business_id', $bot->id)))
            ->with('business')
            ->first();
    }

    public function formattedPhone(): string
    {
        return substr($this->phone, 0, 3).' '.substr($this->phone, 3, 3).' '.substr($this->phone, 6);
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return HasMany<CashShift, $this>
     */
    public function shifts(): HasMany
    {
        return $this->hasMany(CashShift::class);
    }

    /**
     * @return HasOne<CashShift, $this>
     */
    public function openShift(): HasOne
    {
        return $this->hasOne(CashShift::class)->whereNull('closed_at')->latestOfMany('opened_at');
    }
}
