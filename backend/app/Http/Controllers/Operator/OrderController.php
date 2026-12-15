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
use Illuminate\Http\Response;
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
        // Without a printer on the platform the shop prints it by hand.
        if ($order->location->defaultPrinter() === null) {
            try {
                $counter->chargeByHand($order, $request->amount());
            } catch (RuntimeException) {
                return redirect()->route('operator.print-jobs.index')
                    ->withErrors(['order' => "El folio #{$order->folio} ya no está esperando."], 'queue');
            }

            return redirect()->route('operator.print-jobs.index')
                ->with('status', "Folio #{$order->folio} cobrado (".OrderQuote::money($request->amount()).'). Si aún no lo imprimes, está en Últimos trabajos: Abrir para imprimir.');
        }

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

    /**
     * The order's PDFs in one file, opened in the browser to print with any printer.
     */
    public function open(Order $order, OrderCounter $counter): Response|RedirectResponse
    {
        try {
            $pdf = $counter->printable($order->load('printJobs'));
        } catch (RuntimeException) {
            return redirect()->route('operator.print-jobs.index')
                ->withErrors(['order' => "Los archivos del folio #{$order->folio} ya se borraron."], 'queue');
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="pedido-'.$order->folio.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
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
