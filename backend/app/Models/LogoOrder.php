<?php

namespace App\Models;

use App\Enums\LogoAnimation;
use App\Enums\LogoOrderStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's logo to animate.
 */
#[Fillable(['business_id', 'customer_id', 'status', 'folio', 'logo_name', 'logo_path', 'logo_mime', 'animation', 'accepted_at', 'paid_at', 'files_deleted_at'])]
class LogoOrder extends Model
{
    /** When the logo does not arrive, the customer's files go back to being to print. */
    private const EMPTY_DRAFT_HOURS = 2;

    private const DRAFT_HOURS = 24;

    /**
     * The logo the customer is still deciding on in the chat.
     */
    public static function draftFor(Customer $customer): ?self
    {
        $draft = self::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', LogoOrderStatus::drafts())
            ->latest('id')
            ->with(['business', 'customer'])
            ->first();
        if ($draft === null) {
            return null;
        }
        $hours = $draft->status === LogoOrderStatus::AwaitingLogo ? self::EMPTY_DRAFT_HOURS : self::DRAFT_HOURS;

        return $draft->updated_at->lt(now()->subHours($hours)) ? null : $draft;
    }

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
        return [
            'status' => LogoOrderStatus::class,
            'animation' => LogoAnimation::class,
            'accepted_at' => 'datetime',
            'paid_at' => 'datetime',
            'files_deleted_at' => 'datetime',
        ];
    }
}
