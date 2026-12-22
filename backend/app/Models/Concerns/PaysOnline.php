<?php

namespace App\Models\Concerns;

use App\Models\PaymentEvent;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * An order the customer can pay with a Mercado Pago link.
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

    public function hasLivePaymentLink(): bool
    {
        return $this->payment_link !== null && ($this->payment_link_expires_at?->isFuture() ?? false);
    }
}
