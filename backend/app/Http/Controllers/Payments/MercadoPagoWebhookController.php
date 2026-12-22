<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMercadoPagoOrder;
use App\Services\Payments\MercadoPagoClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Mercado Pago says an order changed: check that it signed the notice, answer at once,
 * and look at the order in the queue.
 */
class MercadoPagoWebhookController extends Controller
{
    public function __invoke(Request $request, MercadoPagoClient $mercadoPago): Response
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

        if (($request->query('type') ?? $request->json('type')) === 'order' && preg_match('/^ORD[0-9A-Z]{1,50}$/i', $id) === 1) {
            ProcessMercadoPagoOrder::dispatch($id);
        }

        return response('', 200);
    }
}
