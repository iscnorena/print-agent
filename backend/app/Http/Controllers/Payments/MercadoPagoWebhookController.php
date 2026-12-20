<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\LogoOrder;
use App\Models\Translation;
use App\Services\Logos\LogoDesk;
use App\Services\Payments\MercadoPagoClient;
use App\Services\Translations\TranslationDesk;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Mercado Pago says a payment changed: ask it for the payment itself, and only an approved one
 * for the full amount counts. An error answer makes it try again later.
 */
class MercadoPagoWebhookController extends Controller
{
    public function __invoke(Request $request, MercadoPagoClient $mercadoPago, TranslationDesk $desk, LogoDesk $logos): Response
    {
        abort_unless($mercadoPago->enabled(), 503);

        // PHP turns the query's "data.id" into "data_id".
        $id = (string) ($request->query('data_id') ?? $request->json('data.id'));
        $valid = MercadoPagoClient::validSignature(
            (string) $request->header('x-signature'),
            (string) $request->header('x-request-id'),
            $id,
            (string) config('services.mercadopago.webhook_secret'),
        );
        if (! $valid) {
            logger()->warning('Mercado Pago: invalid webhook signature', ['ip' => $request->ip()]);
            abort(401);
        }
        if (($request->query('type') ?? $request->json('type')) !== 'payment' || preg_match('/^\d{1,30}$/', $id) !== 1) {
            return response('', 200);
        }

        $payment = $mercadoPago->payment($id);
        $order = preg_match('/^(translation|logo)-(\d+)$/', (string) ($payment['external_reference'] ?? ''), $match) === 1
            ? ($match[1] === 'logo'
                ? LogoOrder::with(['business', 'provider', 'customer'])->find((int) $match[2])
                : Translation::with(['business', 'provider', 'customer', 'files'])->find((int) $match[2]))
            : null;
        if ($order === null || ($payment['status'] ?? null) !== 'approved') {
            return response('', 200);
        }
        $total = (float) ($order instanceof LogoOrder ? $order->price : $order->total);
        if (($payment['currency_id'] ?? null) !== 'MXN' || round((float) ($payment['transaction_amount'] ?? 0), 2) < $total) {
            logger()->error('Mercado Pago: a payment does not match its order', ['payment' => $id, 'reference' => $match[0]]);

            return response('', 200);
        }

        if ($order instanceof LogoOrder) {
            $logos->markPaid($order, LogoOrder::VIA_MERCADO_PAGO, $id);
        } else {
            $desk->markPaid($order, Translation::VIA_MERCADO_PAGO, $id);
        }

        return response('', 200);
    }
}
