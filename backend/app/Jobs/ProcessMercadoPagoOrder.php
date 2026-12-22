<?php

namespace App\Jobs;

use App\Models\LogoOrder;
use App\Models\PaymentEvent;
use App\Models\Translation;
use App\Services\Logos\LogoDesk;
use App\Services\Payments\MercadoPagoClient;
use App\Services\Payments\OnlinePayments;
use App\Services\Translations\TranslationDesk;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Mercado Pago said an order changed. Its notice is never trusted: ask for the order, and only one
 * accredited in pesos for the full amount pays, once.
 */
class ProcessMercadoPagoOrder implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 120];

    /** Mercado Pago repeats its notices: one at a time per order. */
    public int $uniqueFor = 300;

    public function __construct(public string $orderId) {}

    public function uniqueId(): string
    {
        return $this->orderId;
    }

    public function handle(MercadoPagoClient $mercadoPago, TranslationDesk $translations, LogoDesk $logos): void
    {
        $order = $mercadoPago->order($this->orderId);
        $payable = self::payableFor((string) ($order['external_reference'] ?? ''));
        if ($payable === null) {
            logger()->warning('Mercado Pago: an order for nothing of ours', ['order' => $this->orderId]);

            return;
        }

        $status = ($order['status'] ?? '?').'/'.($order['status_detail'] ?? '?');
        if ($status !== 'processed/accredited') {
            OnlinePayments::record($payable, PaymentEvent::NOT_PAID, $this->orderId, detail: ['status' => $status], once: true);

            return;
        }

        $paid = round((float) ($order['total_paid_amount'] ?? $order['total_amount'] ?? 0), 2);
        if (($order['currency'] ?? null) !== 'MXN' || $paid < $payable->amountDue()) {
            logger()->error('Mercado Pago: an order does not match what is due', ['order' => $this->orderId, 'reference' => $payable->paymentReference()]);
            OnlinePayments::record($payable, PaymentEvent::WRONG_AMOUNT, $this->orderId, $paid, ['currency' => $order['currency'] ?? null, 'due' => $payable->amountDue()], once: true);

            return;
        }

        $marked = $payable instanceof LogoOrder
            ? $logos->markPaid($payable, LogoOrder::VIA_MERCADO_PAGO, $this->orderId)
            : $translations->markPaid($payable, Translation::VIA_MERCADO_PAGO, $this->orderId);
        if (! $marked) {
            // A repeated notice of this same payment says nothing new.
            if ($payable->payment_reference !== $this->orderId) {
                OnlinePayments::record($payable, PaymentEvent::UNEXPECTED, $this->orderId, $paid, once: true);
            }

            return;
        }
        OnlinePayments::record($payable, PaymentEvent::PAID, $this->orderId, $paid);

        // Only for reports: the payment stands without it.
        try {
            $fee = $mercadoPago->fee($order);
            if ($fee !== null) {
                $payable->update(['payment_fee' => $fee]);
            }
        } catch (Throwable $e) {
            logger()->warning('Mercado Pago: fee not recorded', ['order' => $this->orderId, 'error' => $e->getMessage()]);
        }
    }

    private static function payableFor(string $reference): Translation|LogoOrder|null
    {
        if (preg_match('/^(translation|logo)-(\d+)$/', $reference, $match) !== 1) {
            return null;
        }

        return $match[1] === 'logo'
            ? LogoOrder::with(['business', 'provider', 'customer'])->find((int) $match[2])
            : Translation::with(['business', 'provider', 'customer', 'files'])->find((int) $match[2]);
    }
}
