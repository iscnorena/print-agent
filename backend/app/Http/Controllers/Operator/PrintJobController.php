<?php

namespace App\Http\Controllers\Operator;

use App\Enums\Channel;
use App\Enums\PrinterStatus;
use App\Enums\PrintJobStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Operator\QueuePrintJobRequest;
use App\Http\Requests\Operator\StorePrintJobRequest;
use App\Models\Business;
use App\Models\PrintJob;
use App\Services\PrintJobService;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The counter of the current business: customer jobs waiting to print,
 * direct uploads and the latest jobs.
 */
class PrintJobController extends Controller
{
    public function index(Business $business): View
    {
        return view('operator.print-jobs.index', [
            'printers' => $business->printers()->where('printers.status', PrinterStatus::Active)->orderBy('printers.name')->get(),
            'readyJobs' => $this->readyJobs($business),
            'recentJobs' => $this->recentJobs($business),
        ]);
    }

    /**
     * Both job lists as HTML; the page polls this to show changes live.
     */
    public function list(Business $business): JsonResponse
    {
        return response()->json([
            'ready' => view('operator.print-jobs._ready', ['readyJobs' => $this->readyJobs($business)])->render(),
            'recent' => view('operator.print-jobs._recent', ['recentJobs' => $this->recentJobs($business)])->render(),
        ]);
    }

    public function store(StorePrintJobRequest $request, PrintJobService $service): RedirectResponse
    {
        $printer = $request->printer();
        $file = $request->file('file');

        $job = $service->queueDirect(
            $printer,
            $file->getContent(),
            $file->getClientOriginalName(),
            Channel::Web,
            $request->printOptions(),
        );

        return redirect()
            ->route('operator.print-jobs.index')
            ->with('status', "Folio #{$job->folio} enviado a {$printer->name}.");
    }

    /**
     * "Imprimir" on a customer's job waiting in "ready": apply the operator's
     * final options and send it to the printer.
     */
    public function queue(QueuePrintJobRequest $request, PrintJob $printJob, PrintJobService $service): RedirectResponse
    {
        if ($printJob->status !== PrintJobStatus::Ready) {
            return redirect()
                ->route('operator.print-jobs.index')
                ->withErrors(['job' => "El folio #{$printJob->folio} ya no está esperando para imprimirse."], 'queue');
        }

        $printJob->update($request->printOptions());
        $service->queue($printJob);

        return redirect()
            ->route('operator.print-jobs.index')
            ->with('status', "Folio #{$printJob->folio} enviado a {$printJob->printer->name}.");
    }

    /**
     * QR code of the business's customer page, to print and stick on the counter.
     */
    public function qr(Business $business): Response
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(480, 2), new SvgImageBackEnd));

        return response($writer->writeString($business->url('/subir')), 200, [
            'Content-Type' => 'image/svg+xml',
        ]);
    }

    /**
     * Every customer job waiting at the counter, oldest first.
     *
     * @return Collection<int, PrintJob>
     */
    private function readyJobs(Business $business): Collection
    {
        return PrintJob::query()
            ->forBusiness($business)
            ->where('status', PrintJobStatus::Ready)
            ->with(['customer', 'location'])
            ->orderBy('ready_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, PrintJob>
     */
    private function recentJobs(Business $business): Collection
    {
        return PrintJob::query()
            ->forBusiness($business)
            ->where('status', '!=', PrintJobStatus::Ready)
            ->with(['printer', 'customer'])
            ->latest('id')
            ->limit(15)
            ->get();
    }
}
