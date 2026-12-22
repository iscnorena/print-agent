<?php

namespace App\Services\Payments;

use App\Models\LogoOrder;
use App\Models\PaymentEvent;
use App\Models\Translation;

/**
 * Links to pay orders online, and the history of each charge.
 */
class OnlinePayments
{
    /** A link is offered only while it has this much life left. */
    private const MARGIN_MINUTES = 10;

    public function __construct(private MercadoPagoClient $mercadoPago) {}

    /**
     * A link the customer can still use: the same one while it lasts, a new one once it expired.
     * Null when there is no online payment (not set up, or Mercado Pago failed).
     */
    public function link(Translation|LogoOrder $payable, string $title): ?string
    {
        if ($payable->hasLivePaymentLink()) {
            return $payable->payment_link;
        }

        // Each new link is a new order, with its own idempotency key.
        $attempt = $payable->paymentEvents()->where('event', PaymentEvent::LINK)->count() + 1;
        $order = $this->mercadoPago->createOrder($payable->paymentReference(), $title, $payable->amountDue(), $payable->paymentReference().'-'.$attempt);
        if ($order === null) {
            $payable->update(['payment_link' => null, 'payment_link_expires_at' => null]);

            return null;
        }

        $payable->update([
            'payment_link' => $order['url'],
            'payment_order_id' => $order['id'],
            'payment_link_expires_at' => now()->addHours(MercadoPagoClient::expireHours())->subMinutes(self::MARGIN_MINUTES),
        ]);
        self::record($payable, PaymentEvent::LINK, $order['id'], $payable->amountDue());

        return $order['url'];
    }

    /**
     * The order behind "translation-12" or "logo-7".
     */
    public static function payableFor(string $reference): Translation|LogoOrder|null
    {
        if (preg_match('/^(translation|logo)-(\d+)$/', $reference, $match) !== 1) {
            return null;
        }

        return $match[1] === 'logo'
            ? LogoOrder::with(['business', 'provider', 'customer'])->find((int) $match[2])
            : Translation::with(['business', 'provider', 'customer', 'files'])->find((int) $match[2]);
    }

    /**
     * @param  array<string, mixed>  $detail
     * @param  bool  $once  Mercado Pago repeats its notices: keep one of each.
     */
    public static function record(Translation|LogoOrder $payable, string $event, ?string $orderId, ?float $amount = null, array $detail = [], bool $once = false): void
    {
        $event = ['event' => $event, 'order_id' => $orderId, 'amount' => $amount, 'detail' => $detail ?: null];
        if ($once && $payable->paymentEvents()->get()->contains(fn (PaymentEvent $past): bool => $past->event === $event['event']
            && $past->order_id === $orderId && $past->detail === $event['detail'])) {
            return;
        }
        $payable->paymentEvents()->create($event);
    }
}
