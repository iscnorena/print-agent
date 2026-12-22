<?php

namespace App\Services\Payments;

use App\Models\LogoOrder;
use App\Models\Translation;
use App\Services\Orders\OrderQuote;

/**
 * How the customer can pay an order, in the bot's words: at the counter, by transfer and online,
 * whichever the shop that charges has.
 */
class PaymentText
{
    public static function for(Translation|LogoOrder $payable): string
    {
        $provider = $payable->provider;
        $total = OrderQuote::money($payable->amountDue());
        $counter = 'en el mostrador de '.$provider->pickupPlace().' con tu folio';
        $transfer = $provider->acceptsTransfers()
            ? "por transferencia:\nBanco: {$provider->transfer_bank}\nCLABE: {$provider->transfer_clabe}\nA nombre de: {$provider->transfer_holder}\nConcepto: {$payable->transferConcept()}\n\nCuando la hagas, mándame aquí la foto o captura del comprobante."
            : null;

        if ($payable->hasLivePaymentLink()) {
            return "Paga {$total} en línea: {$payable->payment_link}\n\nLa liga dura ".MercadoPagoClient::expireHours().' horas; si se vence, escríbeme y te mando otra.'
                ."\n\nTambién puedes pagar {$counter}".($transfer !== null ? ", o {$transfer}" : '.');
        }

        return "Paga {$total} {$counter}".($transfer !== null ? ", o {$transfer}" : '.');
    }
}
