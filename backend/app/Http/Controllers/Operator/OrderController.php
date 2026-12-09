<?php

namespace App\Http\Controllers\Operator;

use App\Enums\ReprintReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Operator\ChargeOrderRequest;
use App\Http\Requests\Operator\ReprintOrderRequest;
use App\Models\Order;
use App\Services\Orders\OrderCounter;
use App\Services\Orders\OrderQuote;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A WhatsApp order at the counter: charge and print, print again, download its files.
 */
class OrderController extends Controller
{
    public function charge(ChargeOrderRequest $request, Order $order, OrderCounter $counter): RedirectResponse
    {
        try {
            $counter->chargeAndPrint($order, $request->amount(), $request->paper());
        } catch (RuntimeException) {
            return redirect()->route('operator.print-jobs.index')
                ->withErrors(['order' => "El folio #{$order->folio} ya no está esperando para imprimirse."], 'queue');
        }

        return redirect()->route('operator.print-jobs.index')
            ->with('status', "Folio #{$order->folio} cobrado (".OrderQuote::money($request->amount()).') y enviado a imprimir.'.PrintJobController::paperReminder($request->paper()));
    }

    public function reprint(ReprintOrderRequest $request, Order $order, OrderCounter $counter): RedirectResponse
    {
        try {
            $count = $counter->reprint($order, ReprintReason::from($request->validated('reason')), $request->user(), $request->pages());
        } catch (InvalidArgumentException) {
            return redirect()->route('operator.print-jobs.index')
                ->withErrors(['order' => "Esas páginas no están en el folio #{$order->folio}. Revisa los números."], 'queue');
        } catch (RuntimeException) {
            return redirect()->route('operator.print-jobs.index')
                ->withErrors(['order' => "El folio #{$order->folio} no se puede reimprimir (todavía no se imprime o ya se borraron sus archivos)."], 'queue');
        }

        return redirect()->route('operator.print-jobs.index')
            ->with('status', "Folio #{$order->folio} enviado otra vez a imprimir".($request->pages() !== null ? ', solo las páginas elegidas' : '')." ({$count} ".($count === 1 ? 'trabajo' : 'trabajos').'), sin cobrar.');
    }

    public function download(Order $order, OrderCounter $counter): BinaryFileResponse|RedirectResponse
    {
        try {
            $file = $counter->download($order->load('files'));
        } catch (RuntimeException) {
            return redirect()->route('operator.print-jobs.index')
                ->withErrors(['order' => "Los archivos del folio #{$order->folio} ya se borraron."], 'queue');
        }

        return response()->download($file['path'], $file['name'])->deleteFileAfterSend($file['temporary']);
    }
}
