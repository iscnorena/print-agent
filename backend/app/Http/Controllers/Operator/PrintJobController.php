<?php

namespace App\Http\Controllers\Operator;

use App\Enums\Channel;
use App\Enums\CustomerStanding;
use App\Enums\OrderStatus;
use App\Enums\Paper;
use App\Enums\PaperSize;
use App\Enums\PrinterStatus;
use App\Enums\PrintJobStatus;
use App\Enums\ReprintReason;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Operator\QueuePrintJobRequest;
use App\Http\Requests\Operator\ReprintOrderRequest;
use App\Http\Requests\Operator\StorePrintJobRequest;
use App\Models\Business;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Services\Agent\AgentPackage;
use App\Services\Alerts\TelegramClient;
use App\Services\Customers\CustomerStandings;
use App\Services\Documents\CounterPoster;
use App\Services\Documents\PdfWorkspace;
use App\Services\Documents\UploadPreparer;
use App\Services\Images\ImageBank;
use App\Services\Orders\OrderQuote;
use App\Services\PrintJobService;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The counter of the current business: customer jobs waiting to print,
 * direct uploads and the latest jobs.
 */
class PrintJobController extends Controller
{
    public function index(Business $business, TelegramClient $telegram, AgentPackage $agent, ImageBank $images): View
    {
        return view('operator.print-jobs.index', [
            'imageSearch' => $images->enabled(),
            'printers' => $this->activePrinters($business),
            'telegramLink' => $telegram->enabled() ? $telegram->startLink($business->telegramLinkCode()) : null,
            'agentVersion' => $agent->available() ? $agent->version() : null,
            'reprintReasons' => ReprintReason::cases(),
            'cashierAccounts' => $business->users()->where('role', UserRole::Cashier)->orderBy('name')->get(),
            ...$this->lists($business),
        ]);
    }

    /**
     * Both lists as HTML; the page polls this to show changes live.
     */
    public function list(Business $business): JsonResponse
    {
        $lists = $this->lists($business);

        return response()->json([
            'alerts' => view('operator.print-jobs._alerts', ['printers' => $this->activePrinters($business)])->render(),
            'ready' => view('operator.print-jobs._ready', $lists)->render(),
            'recent' => view('operator.print-jobs._recent', $lists)->render(),
        ]);
    }

    /**
     * What waits to be printed (WhatsApp orders and web jobs) and what was done lately.
     *
     * @return array{readyOrders: Collection<int, Order>, readyJobs: Collection<int, PrintJob>, standings: array<int, array{standing: CustomerStanding, pickedUp: int, leftBehind: int}>, recentOrders: Collection<int, Order>, recentJobs: Collection<int, PrintJob>}
     */
    private function lists(Business $business): array
    {
        $readyOrders = Order::query()
            ->where('business_id', $business->id)
            ->where('status', OrderStatus::Confirmed)
            ->whereHas('printJobs', fn ($query) => $query->where('status', PrintJobStatus::Ready)->whereNull('reprint_of_id'))
            ->with(['customer', 'files', 'printJobs', 'business', 'location'])
            ->orderBy('confirmed_at')
            ->get();
        $readyJobs = $this->readyJobs($business);

        return [
            'readyOrders' => $readyOrders,
            'readyJobs' => $readyJobs,
            'standings' => app(CustomerStandings::class)->for([...$readyOrders->pluck('customer_id'), ...$readyJobs->pluck('customer_id')]),
            'recentOrders' => Order::query()
                ->where('business_id', $business->id)
                ->where('status', OrderStatus::Confirmed)
                ->whereDoesntHave('printJobs', fn ($query) => $query->where('status', PrintJobStatus::Ready)->whereNull('reprint_of_id'))
                ->with(['customer', 'files', 'printJobs', 'business', 'location'])
                ->latest('confirmed_at')
                ->limit(10)
                ->get(),
            'recentJobs' => $this->recentJobs($business),
        ];
    }

    public function store(StorePrintJobRequest $request, UploadPreparer $preparer, PrintJobService $service): RedirectResponse
    {
        $printer = $request->printer();
        $upload = $request->preparedUpload($preparer);

        // Oficio needs its paper loaded first: ask before printing.
        if ($upload->pageSize === PaperSize::Oficio) {
            $job = $service->holdDirect($printer, $upload, Channel::Web, $request->printOptionsFor($upload));

            return redirect()->route('operator.print-jobs.index')->with('open_job', $job->id);
        }

        $job = $service->queueDirect($printer, $upload, Channel::Web, $request->printOptionsFor($upload));

        $blurry = match ($upload->blurry) {
            0 => '',
            1 => ' Ojo: 1 foto tiene poca resolución y puede salir borrosa.',
            default => " Ojo: {$upload->blurry} fotos tienen poca resolución y pueden salir borrosas.",
        };

        return redirect()
            ->route('operator.print-jobs.index')
            ->with('status', "Folio #{$job->folio} enviado a {$printer->name}.".self::total($job).$blurry);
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

        $request->checkPageRange($request->printOptions()['page_range'], $printJob->total_pages);
        $printJob->fill([...$request->printOptions(), 'paper' => $request->paper()]);
        $printJob->price = $printJob->quote($request->paper()) ?? $printJob->price;
        $printJob->save();
        $service->queue($printJob);

        return redirect()
            ->route('operator.print-jobs.index')
            ->with('status', "Folio #{$printJob->folio} enviado a {$printJob->printer->name}.".self::total($printJob).self::paperReminder($printJob->paper));
    }

    /**
     * The print agent, to install or update it on the printer's computer.
     */
    public function agent(AgentPackage $agent): BinaryFileResponse
    {
        abort_unless($agent->available(), 404);

        return response()->download($agent->zip(), 'agente-impresion.zip', ['Content-Type' => 'application/zip']);
    }

    /**
     * The next job is letter again, and the printer has a single tray.
     */
    public static function paperReminder(Paper $paper): string
    {
        return $paper === Paper::Oficio ? ' Cuando termine, regresa el papel carta a la impresora.' : '';
    }

    /**
     * " Total: $14." for jobs whose pages were measured.
     */
    private static function total(PrintJob $job): string
    {
        $total = $job->quote();

        return $total === null ? '' : ' Total: '.OrderQuote::money($total).'.';
    }

    /**
     * "Reimprimir" on a printed job from the page or the counter: same file and
     * options, no charge, with the reason for the waste report.
     */
    public function reprint(ReprintOrderRequest $request, PrintJob $printJob, PrintJobService $service): RedirectResponse
    {
        $folio = $printJob->folio ?? $printJob->id;
        if (! $printJob->canBeReprinted()) {
            return redirect()->route('operator.print-jobs.index')
                ->withErrors(['job' => "El folio #{$folio} no se puede reimprimir (todavía no se imprime o ya se borró su archivo)."], 'queue');
        }

        try {
            $pages = $request->pages();
            $reprint = $service->reprint($printJob, ReprintReason::from($request->validated('reason')), $request->user(), $pages === null ? null : ($pages[0] ?? []));
        } catch (InvalidArgumentException) {
            return redirect()->route('operator.print-jobs.index')
                ->withErrors(['job' => "Esas páginas no están en el folio #{$folio}. Revisa los números."], 'queue');
        } catch (RuntimeException) {
            return redirect()->route('operator.print-jobs.index')
                ->withErrors(['job' => "El folio #{$folio} no se pudo reimprimir: no hay una impresora activa."], 'queue');
        }

        return redirect()->route('operator.print-jobs.index')
            ->with('status', "Folio #{$folio} enviado otra vez a {$reprint->printer->name}, sin cobrar.".self::paperReminder($reprint->paper));
    }

    /**
     * The job's PDF, to check it or print it by hand with other settings; with
     * ?original=1, the Word or Excel file it was converted from.
     */
    public function download(Request $request, PrintJob $printJob): StreamedResponse|RedirectResponse
    {
        $disk = Storage::disk(config('printing.disk'));
        $original = $request->boolean('original');
        $path = $original ? $printJob->original_path : $printJob->pdf_path;
        if ($path === null || ! $disk->exists($path)) {
            return redirect()->route('operator.print-jobs.index')
                ->withErrors(['job' => 'El archivo del folio #'.($printJob->folio ?? $printJob->id).' ya se borró.'], 'queue');
        }

        return $disk->download($path, $original ? $printJob->original_name : $printJob->pdfName());
    }

    /**
     * Stop every phone of this business from getting printer alerts.
     */
    public function telegramOff(Business $business): RedirectResponse
    {
        $business->update(['telegram_chat_ids' => null, 'telegram_link_code' => null]);

        return redirect()->route('operator.print-jobs.index')->with('status', 'Ya no se mandan avisos por Telegram. El enlace anterior dejó de servir.');
    }

    /**
     * "Cerrar hoy": the bot tells new customers when the shop opens again.
     */
    public function closeToday(Business $business): RedirectResponse
    {
        $business->closeToday();

        return redirect()->route('operator.print-jobs.index')->with('status', 'Listo, hoy queda cerrado. El bot avisa que abren '.$business->nextOpeningText().'.');
    }

    public function reopen(Business $business): RedirectResponse
    {
        $business->reopen();

        return redirect()->route('operator.print-jobs.index')->with('status', 'Listo, ya está abierto otra vez.');
    }

    /**
     * @return Collection<int, Printer>
     */
    private function activePrinters(Business $business): Collection
    {
        return $business->printers()->where('printers.status', PrinterStatus::Active)->orderBy('printers.name')->get();
    }

    /**
     * The counter's poster that opens the bot's chat, ready to print or download.
     */
    public function poster(Business $business, CounterPoster $poster, PdfWorkspace $workspace): RedirectResponse
    {
        abort_if($business->botNumber() === null, 404);

        return redirect()->route('operator.pdf-tools.show', $workspace->put($business, $poster->render($business), 'Cartel de WhatsApp.pdf'));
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
            ->whereNull('order_id')
            ->where('status', PrintJobStatus::Ready)
            ->with(['customer', 'location.business'])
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
            ->whereNull('order_id')
            ->where('status', '!=', PrintJobStatus::Ready)
            ->with(['printer', 'customer', 'reprintOf'])
            ->latest('id')
            ->limit(15)
            ->get();
    }
}
