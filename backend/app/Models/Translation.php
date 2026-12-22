<?php

namespace App\Models;

use App\Enums\TranslationStatus;
use App\Models\Concerns\PaysOnline;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Documents a customer wants from English into Spanish. A person at the provider shop
 * translates them outside the system; here go the price, the payment and the delivery.
 */
#[Fillable([
    'business_id', 'provider_id', 'customer_id', 'folio', 'status', 'page_price', 'total', 'last_file_at', 'quoted_at', 'accepted_at',
    'payment_link', 'paid_at', 'paid_via', 'payment_reference', 'payment_order_id', 'payment_link_expires_at', 'payment_fee', 'receipt_path', 'receipt_media_id', 'receipt_at', 'due_at', 'ready_at', 'delivered_at', 'cancelled_at', 'files_deleted_at', 'window_asked_at',
])]
class Translation extends Model
{
    use PaysOnline;

    public const DUE_HOURS = 24;

    public const VIA_COUNTER = 'counter';

    public const VIA_MERCADO_PAGO = 'mercadopago';

    public const VIA_TRANSFER = 'transfer';

    public static function statusToPay(): TranslationStatus
    {
        return TranslationStatus::AwaitingPayment;
    }

    public function paymentReference(): string
    {
        return "translation-{$this->id}";
    }

    public function amountDue(): float
    {
        return round((float) $this->total, 2);
    }

    /** A draft without files stops taking the customer's files after this long. */
    private const EMPTY_DRAFT_HOURS = 2;

    private const DRAFT_HOURS = 24;

    /**
     * The translation the customer is still putting together in the chat.
     */
    public static function draftFor(Customer $customer): ?self
    {
        $draft = self::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', TranslationStatus::drafts())
            ->latest('id')
            ->with(['files', 'business', 'provider', 'customer'])
            ->first();
        if ($draft === null) {
            return null;
        }
        $hours = $draft->files->isEmpty() ? self::EMPTY_DRAFT_HOURS : self::DRAFT_HOURS;

        return $draft->updated_at->lt(now()->subHours($hours)) ? null : $draft;
    }

    /**
     * What a shop sees: what was ordered there and, at the provider, everything it translates.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, Business $business): void
    {
        $query->where(fn (Builder $query) => $query->where('business_id', $business->id)->orWhere('provider_id', $business->id));
    }

    public static function countPages(int $pages): string
    {
        return $pages === 1 ? '1 página' : "{$pages} páginas";
    }

    public function isProvider(Business $business): bool
    {
        return $this->provider_id === $business->id;
    }

    public function pages(): int
    {
        return (int) $this->files->sum('pages');
    }

    public function isLate(): bool
    {
        return $this->status === TranslationStatus::InProgress && $this->due_at !== null && $this->due_at->isPast();
    }

    /**
     * Opens the shop's own WhatsApp with a notice for the customer. It carries a link to the bot's
     * chat: when they send that message, the bot can write again and delivers the translation.
     */
    public function noticeLink(): ?string
    {
        $bot = $this->business->botChatLink();
        if ($bot === null || $this->customer->phone === null) {
            return null;
        }
        $toBot = $bot.'?text='.rawurlencode("Hola, quiero recibir mi traducción {$this->folio}");

        return 'https://wa.me/52'.$this->customer->phone.'?text='.rawurlencode("Hola, tu traducción {$this->folio} ya está lista. Para recibirla toca aquí y manda el mensaje: {$toBot}");
    }

    public function storageDir(): string
    {
        return 'translations/'.Order::month($this->created_at ?? now()).'/'.$this->id;
    }

    /**
     * @return HasMany<TranslationFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(TranslationFile::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'provider_id');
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
            'status' => TranslationStatus::class,
            'page_price' => 'decimal:2',
            'total' => 'decimal:2',
            'last_file_at' => 'datetime',
            'quoted_at' => 'datetime',
            'accepted_at' => 'datetime',
            'paid_at' => 'datetime',
            'payment_link_expires_at' => 'datetime',
            'receipt_at' => 'datetime',
            'payment_fee' => 'decimal:2',
            'due_at' => 'datetime',
            'ready_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'files_deleted_at' => 'datetime',
            'window_asked_at' => 'datetime',
        ];
    }
}
