<?php

namespace App\Models;

use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['business_id', 'wa_id', 'phone', 'profile_name', 'pickup_business_id', 'pickup_chosen_at'])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory;

    /**
     * Reduce a Mexican phone to its 10 national digits, accepting spaces,
     * dashes and the 52 / 521 country prefixes. Returns null when it is not one.
     */
    public static function normalizePhone(string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', $phone);

        $national = match (true) {
            strlen($digits) === 10 => $digits,
            strlen($digits) === 12 && str_starts_with($digits, '52') => substr($digits, 2),
            strlen($digits) === 13 && str_starts_with($digits, '521') => substr($digits, 3),
            default => null,
        };

        return $national !== null && $national[0] !== '0' ? $national : null;
    }

    /**
     * Phone grouped for reading aloud at the counter, e.g. "744 123 4567".
     */
    public function formattedPhone(): ?string
    {
        if ($this->phone === null) {
            return null;
        }

        return substr($this->phone, 0, 3).' '.substr($this->phone, 3, 3).' '.substr($this->phone, 6);
    }

    /**
     * The shop where the customer picks up: one the bot's shop serves, or the bot's shop itself.
     */
    public function shopFor(Business $host): Business
    {
        if ($this->pickup_business_id === null) {
            return $host;
        }

        $shop = $this->pickupShop;

        return $shop !== null && $shop->is_active && $shop->host_business_id === $host->id ? $shop : $host;
    }

    /**
     * A new customer of a bot that serves other shops: they say first where they pick up.
     * Who already ordered keeps the bot's own shop, as always.
     */
    public function needsPickupChoice(Business $host): bool
    {
        return $this->pickup_chosen_at === null
            && $host->servesOtherShops()
            && ! Order::query()->where('customer_id', $this->id)->whereNotNull('confirmed_at')->exists();
    }

    public function choosePickup(Business $host, Business $shop): void
    {
        $this->update([
            'pickup_business_id' => $shop->id === $host->id ? null : $shop->id,
            'pickup_chosen_at' => now(),
        ]);
        $this->unsetRelation('pickupShop');
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function pickupShop(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'pickup_business_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['pickup_chosen_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return HasMany<PrintJob, $this>
     */
    public function printJobs(): HasMany
    {
        return $this->hasMany(PrintJob::class);
    }
}
