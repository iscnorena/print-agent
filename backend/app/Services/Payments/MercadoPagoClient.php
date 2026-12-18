<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Mercado Pago's Checkout Pro: a payment link, and the payments its webhook announces.
 * Customers' names and phones are never sent.
 */
class MercadoPagoClient
{
    public function enabled(): bool
    {
        return filled(config('services.mercadopago.token')) && filled(config('services.mercadopago.webhook_secret'));
    }

    /**
     * A link to pay an amount in pesos, or null when Mercado Pago could not make it (logged).
     */
    public function paymentLink(string $reference, string $title, float $amount, int $validDays): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        try {
            $link = $this->request()->post('checkout/preferences', [
                'items' => [['title' => $title, 'quantity' => 1, 'unit_price' => round($amount, 2), 'currency_id' => 'MXN']],
                'external_reference' => $reference,
                'notification_url' => rtrim((string) config('app.url'), '/').route('mercadopago.webhook', absolute: false),
                'expires' => true,
                'expiration_date_to' => now()->addDays($validDays)->format('Y-m-d\TH:i:s.vP'),
            ])->throw()->json('init_point');
        } catch (RequestException|ConnectionException $e) {
            logger()->error('Mercado Pago: could not make a payment link', ['reference' => $reference, 'error' => $e->getMessage()]);

            return null;
        }

        return is_string($link) && str_starts_with($link, 'https://') ? $link : null;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RequestException|ConnectionException
     */
    public function payment(string $id): array
    {
        return (array) $this->request()->get('v1/payments/'.rawurlencode($id))->throw()->json();
    }

    /**
     * Whether a notification really comes from Mercado Pago: "ts=…,v1=…" signs the payment id and the request id.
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
        $signed = 'id:'.strtolower($dataId).';'.($requestId !== '' ? "request-id:{$requestId};" : '')."ts:{$parts['ts']};";

        return hash_equals(hash_hmac('sha256', $signed, $secret), $parts['v1']);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl('https://api.mercadopago.com')
            ->withToken((string) config('services.mercadopago.token'))
            ->acceptJson()
            ->timeout(15);
    }
}
