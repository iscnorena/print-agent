<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Mercado Pago's Checkout Pro through its Orders API: a link to pay, and the orders its webhook announces.
 * Customers' names and phones are never sent.
 */
class MercadoPagoClient
{
    /** Longest text a card statement shows. */
    private const DESCRIPTOR_LENGTH = 22;

    public function enabled(): bool
    {
        return filled(config('services.mercadopago.token')) && filled(config('services.mercadopago.webhook_secret'));
    }

    public static function expireHours(): int
    {
        return max(1, (int) config('services.mercadopago.expire_hours', 48));
    }

    /**
     * An order to pay an amount in pesos and the link to pay it, or null when it could not be made (logged).
     *
     * @return array{id: string, url: string}|null
     */
    public function createOrder(string $reference, string $title, float $amount, string $idempotencyKey): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $total = number_format($amount, 2, '.', '');
        $body = [
            'type' => 'online',
            'processing_mode' => 'manual',
            'total_amount' => $total,
            'external_reference' => $reference,
            'expiration_time' => 'PT'.self::expireHours().'H',
            'description' => $title,
            'items' => [['external_code' => $reference, 'title' => $title, 'quantity' => 1, 'unit_price' => $total]],
            'config' => ['statement_descriptor' => mb_substr((string) config('services.mercadopago.statement_descriptor'), 0, self::DESCRIPTOR_LENGTH)],
        ];
        if (filled($back = config('services.mercadopago.back_url'))) {
            $body['config']['online'] = ['success_url' => $back, 'pending_url' => $back, 'failure_url' => $back, 'auto_return' => 'approved'];
        }

        try {
            $order = $this->request()->withHeaders(['X-Idempotency-Key' => $idempotencyKey])->post('v1/orders', $body)->throw()->json();
        } catch (RequestException|ConnectionException $e) {
            logger()->error('Mercado Pago: could not create an order', ['reference' => $reference, 'error' => $e->getMessage()]);

            return null;
        }

        $url = $order['checkout_url'] ?? null;
        if (! is_string($url) || ! str_starts_with($url, 'https://') || blank($order['id'] ?? null)) {
            logger()->error('Mercado Pago: an order came without its link', ['reference' => $reference]);

            return null;
        }

        return ['id' => (string) $order['id'], 'url' => $url];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RequestException|ConnectionException
     */
    public function order(string $id): array
    {
        return (array) $this->request()->get('v1/orders/'.rawurlencode($id))->throw()->json();
    }

    /**
     * What Mercado Pago charged the shop for a paid order, in pesos. The order does not say: each payment does.
     *
     * @param  array<string, mixed>  $order
     *
     * @throws RequestException|ConnectionException
     */
    public function fee(array $order): ?float
    {
        $payments = collect(data_get($order, 'transactions.payments', []))
            ->filter(fn ($payment): bool => is_array($payment) && ($payment['status'] ?? null) === 'processed' && filled($payment['reference_id'] ?? null));
        if ($payments->isEmpty()) {
            return null;
        }

        return round($payments->sum(fn (array $payment): float => (float) collect(
            $this->request()->get('v1/payments/'.rawurlencode((string) $payment['reference_id']))->throw()->json('fee_details', []),
        )->where('fee_payer', 'collector')->sum('amount')), 2);
    }

    /**
     * Whether a notice really comes from Mercado Pago: "ts=…,v1=…" signs the order id and the request id.
     * The id may be signed as it comes or in lowercase.
     */
    public static function validSignature(string $header, string $requestId, string $dataId, string $secret): bool
    {
        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[trim($key)] = trim($value);
        }
        if (! isset($parts['ts'], $parts['v1']) || $secret === '') {
            return false;
        }

        foreach (array_unique([$dataId, strtolower($dataId)]) as $id) {
            $signed = ($id !== '' ? "id:{$id};" : '').($requestId !== '' ? "request-id:{$requestId};" : '')."ts:{$parts['ts']};";
            if (hash_equals(hash_hmac('sha256', $signed, $secret), $parts['v1'])) {
                return true;
            }
        }

        return false;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl('https://api.mercadopago.com')
            ->withToken((string) config('services.mercadopago.token'))
            ->acceptJson()
            ->timeout(15);
    }
}
