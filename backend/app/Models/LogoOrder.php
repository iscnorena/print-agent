<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's logo to animate.
 */
#[Fillable(['business_id', 'customer_id', 'logo_name', 'logo_path', 'logo_mime', 'paid_at', 'files_deleted_at'])]
class LogoOrder extends Model
{
    public function isSvg(): bool
    {
        return $this->logo_mime === 'image/svg+xml';
    }

    public function storageDir(): string
    {
        return 'logos/'.Order::month($this->created_at ?? now()).'/'.$this->id;
    }

    /**
     * @return HasMany<LogoRender, $this>
     */
    public function renders(): HasMany
    {
        return $this->hasMany(LogoRender::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'files_deleted_at' => 'datetime'];
    }
}
