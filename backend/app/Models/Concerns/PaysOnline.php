<?php

namespace App\Models\Concerns;

use App\Models\PaymentEvent;
use App\Services\Orders\OrderQuote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * An order the customer can pay at the counter, by transfer or with a Mercado Pago link.
 */
trait PaysOnline
{
    /** "translation-12": how Mercado Pago's notices find this order. */
    abstract public function paymentReference(): string;

    abstract public function amountDue(): float;

    /**
     * @return MorphMany<PaymentEvent, $this>
     */
    public function paymentEvents(): MorphMany
    {
        return $this->morphMany(PaymentEvent::class, 'payable')->orderBy('id');
    }

    /** "T12": what the customer writes on the transfer. Banks refuse the folio's hyphen. */
    public function transferConcept(): string
    {
        return strtok((string) $this->folio, '-') ?: '';
    }

    public function paidViaText(): string
    {
        return match ($this->paid_via) {
            self::VIA_MERCADO_PAGO => 'en línea',
            self::VIA_TRANSFER => 'por transferencia',
            default => 'en mostrador',
        };
    }

    /**
     * How the paid orders of a query were paid: "$3 en mostrador, $5 por transferencia".
     *
     * @param  Builder<covariant self>  $paid
     */
    public static function paidByWay(Builder $paid, string $column): string
    {
        return (clone $paid)->selectRaw("paid_via, sum({$column}) as charged")->groupBy('paid_via')->orderBy('paid_via')->get()
            ->map(fn (self $way): string => OrderQuote::money((float) $way->getAttribute('charged')).' '.$way->paidViaText())
            ->implode(', ');
    }

    public function hasLivePaymentLink(): bool
    {
        return $this->payment_link !== null && ($this->payment_link_expires_at?->isFuture() ?? false);
    }
}
