<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Translation;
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
    public function __invoke(Request $request, MercadoPagoClient $mercadoPago, TranslationDesk $desk): Response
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
        $translation = preg_match('/^translation-(\d+)$/', (string) ($payment['external_reference'] ?? ''), $match) === 1
            ? Translation::with(['business', 'provider', 'customer', 'files'])->find((int) $match[1])
            : null;
        if ($translation === null || ($payment['status'] ?? null) !== 'approved') {
            return response('', 200);
        }
        if (($payment['currency_id'] ?? null) !== 'MXN' || round((float) ($payment['transaction_amount'] ?? 0), 2) < (float) $translation->total) {
            logger()->error('Mercado Pago: a payment does not match its translation', ['payment' => $id, 'translation_id' => $translation->id]);

            return response('', 200);
        }

        $desk->markPaid($translation, Translation::VIA_MERCADO_PAGO, $id);

        return response('', 200);
    }
}
