<?php

namespace App\Models;

use App\Enums\LogoAnimation;
use App\Enums\LogoOrderStatus;
use App\Enums\LogoRenderStatus;
use App\Models\Concerns\PaysOnline;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's logo to animate.
 */
#[Fillable(['business_id', 'provider_id', 'customer_id', 'status', 'folio', 'logo_name', 'logo_path', 'logo_mime', 'animation', 'price', 'payment_link', 'accepted_at', 'paid_at', 'paid_via', 'payment_reference', 'payment_order_id', 'payment_link_expires_at', 'payment_fee', 'receipt_path', 'receipt_media_id', 'receipt_at', 'delivered_at', 'files_deleted_at'])]
class LogoOrder extends Model
{
    use PaysOnline;

    public const VIA_COUNTER = 'counter';

    public const VIA_MERCADO_PAGO = 'mercadopago';

    public const VIA_TRANSFER = 'transfer';

    public static function statusToPay(): LogoOrderStatus
    {
        return LogoOrderStatus::Chosen;
    }

    public function paymentReference(): string
    {
        return "logo-{$this->id}";
    }

    public function amountDue(): float
    {
        return round((float) $this->price, 2);
    }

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
            ->with(['business', 'provider', 'customer'])
            ->first();
        if ($draft === null) {
            return null;
        }
        $hours = $draft->status === LogoOrderStatus::AwaitingLogo ? self::EMPTY_DRAFT_HOURS : self::DRAFT_HOURS;

        return $draft->updated_at->lt(now()->subHours($hours)) ? null : $draft;
    }

    /**
     * The video a person has to look at, if the last one asked for is waiting for that.
     */
    public function inReview(): ?LogoRender
    {
        $last = $this->renders->last();

        return $last?->status === LogoRenderStatus::Review && in_array($this->status, [LogoOrderStatus::Rendering, LogoOrderStatus::Paid], true) ? $last : null;
    }

    /**
     * The paid videos, once they are ready to go out.
     */
    public function finished(): ?LogoRender
    {
        $final = $this->renders->last(fn (LogoRender $render): bool => $render->is_final);

        return $final?->status === LogoRenderStatus::Done ? $final : null;
    }

    /**
     * The sample they chose.
     */
    public function sample(): ?LogoRender
    {
        return $this->renders->last(fn (LogoRender $render): bool => ! $render->is_final && $render->status === LogoRenderStatus::Done && $render->animation === $this->animation);
    }

    /**
     * Opens the shop's own WhatsApp with a notice for the customer. It carries a link to the bot's
     * chat: when they send that message, the bot can write again and delivers the videos.
     */
    public function noticeLink(): ?string
    {
        $bot = $this->business->botChatLink();
        if ($bot === null || $this->customer?->phone === null) {
            return null;
        }
        $toBot = $bot.'?text='.rawurlencode("Hola, quiero recibir mi logo {$this->folio}");

        return 'https://wa.me/52'.$this->customer->phone.'?text='.rawurlencode("Hola, tu logo animado {$this->folio} ya está listo. Para recibirlo toca aquí y manda el mensaje: {$toBot}");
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
            'status' => LogoOrderStatus::class,
            'animation' => LogoAnimation::class,
            'price' => 'decimal:2',
            'accepted_at' => 'datetime',
            'paid_at' => 'datetime',
            'payment_link_expires_at' => 'datetime',
            'receipt_at' => 'datetime',
            'payment_fee' => 'decimal:2',
            'delivered_at' => 'datetime',
            'files_deleted_at' => 'datetime',
        ];
    }
}
