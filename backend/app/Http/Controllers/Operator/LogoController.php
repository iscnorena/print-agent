<?php

namespace App\Http\Controllers\Operator;

use App\Enums\LogoOrderStatus;
use App\Enums\LogoRenderStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\LogoOrder;
use App\Models\LogoRender;
use App\Services\Logos\LogoDesk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Logos": the shop whose bot sells them looks at the ones with warnings, charges and delivers.
 */
class LogoController extends Controller
{
    /** Finished ones listed at the end. */
    private const HISTORY = 30;

    public function index(Business $business): View
    {
        $open = LogoOrder::query()
            ->where('provider_id', $business->id)
            ->whereIn('status', [LogoOrderStatus::Rendering, LogoOrderStatus::Chosen, LogoOrderStatus::Paid])
            ->with(['renders', 'customer', 'business', 'provider'])
            ->orderBy('id')
            ->get();
        [$review, $rest] = $open->partition(fn (LogoOrder $order): bool => $order->inReview() !== null);

        $month = now(config('printing.display_timezone'))->startOfMonth()->utc();
        $paid = LogoOrder::query()->where('provider_id', $business->id)->whereNotNull('price')->where('paid_at', '>=', $month);

        return view('operator.logos.index', [
            'business' => $business,
            'groups' => [
                'Por revisar' => $review,
                'Por pagar' => $rest->where('status', LogoOrderStatus::Chosen),
                'Pagados, sin entregar' => $rest->where('status', LogoOrderStatus::Paid),
                'Últimos terminados' => LogoOrder::query()
                    ->where('provider_id', $business->id)
                    ->whereNotNull('folio')
                    ->whereIn('status', [LogoOrderStatus::Delivered, LogoOrderStatus::Cancelled])
                    ->with(['renders', 'customer', 'business', 'provider'])
                    ->latest('updated_at')
                    ->limit(self::HISTORY)
                    ->get(),
            ],
            'price' => (float) $business->price_logo,
            'monthTotal' => (float) (clone $paid)->sum('price'),
            'monthCount' => (clone $paid)->count(),
            'monthWays' => LogoOrder::paidByWay($paid, 'price'),
        ]);
    }

    /**
     * Send the video in review as it is.
     */
    public function approve(LogoOrder $logoOrder, LogoDesk $desk): RedirectResponse
    {
        $render = $logoOrder->inReview();
        abort_unless($render !== null && $desk->resolve($render, null), 409);

        return $this->back('Video aprobado. Le llega al cliente por WhatsApp.', $logoOrder);
    }

    /**
     * The sample is no good: the customer reads why and picks another.
     */
    public function reject(Request $request, LogoOrder $logoOrder, LogoDesk $desk): RedirectResponse
    {
        $data = $request->validateWithBag("logo{$logoOrder->id}", ['reason' => ['required', 'string', 'max:200']], ['reason.*' => 'Escribe el motivo, es lo que va a leer el cliente.']);
        $render = $logoOrder->inReview();
        abort_unless($render !== null && $desk->resolve($render, $data['reason']), 409);

        return $this->back('Muestra rechazada. El cliente recibe el motivo y puede elegir otra animación.', $logoOrder);
    }

    /**
     * Make the paid videos again.
     */
    public function remake(LogoOrder $logoOrder, LogoDesk $desk): RedirectResponse
    {
        abort_unless($desk->remake($logoOrder), 409);

        return $this->back("Los videos de {$logoOrder->folio} se están haciendo otra vez.", $logoOrder);
    }

    public function paid(Request $request, LogoOrder $logoOrder, LogoDesk $desk): RedirectResponse
    {
        return $this->back($desk->markPaid($logoOrder, $request->input('via') === LogoOrder::VIA_TRANSFER ? LogoOrder::VIA_TRANSFER : LogoOrder::VIA_COUNTER)
            ? "Pago de {$logoOrder->folio} registrado. Los videos quedan en unos minutos."
            : "El logo {$logoOrder->folio} ya estaba pagado o cancelado.", $logoOrder);
    }

    public function delivered(LogoOrder $logoOrder): RedirectResponse
    {
        abort_unless($logoOrder->status === LogoOrderStatus::Paid && $logoOrder->finished() !== null, 409);
        $logoOrder->update(['status' => LogoOrderStatus::Delivered, 'delivered_at' => now()]);

        return $this->back("Logo {$logoOrder->folio} entregado.", $logoOrder);
    }

    public function cancel(LogoOrder $logoOrder, LogoDesk $desk): RedirectResponse
    {
        // A paid one needs a refund first, and that is for a person to settle.
        abort_unless($logoOrder->status === LogoOrderStatus::Chosen, 409);
        $desk->cancel($logoOrder);

        return $this->back("Logo {$logoOrder->folio} cancelado.", $logoOrder);
    }

    /**
     * The customer's file, always as a download: an SVG opened here could run scripts.
     */
    public function original(LogoOrder $logoOrder): StreamedResponse
    {
        $disk = Storage::disk(config('printing.disk'));
        abort_if($logoOrder->logo_path === null || ! $disk->exists($logoOrder->logo_path), 404);

        return $disk->download($logoOrder->logo_path, str_replace(['/', '\\', '%'], '-', (string) $logoOrder->logo_name), ['Cache-Control' => 'private, no-store', 'Content-Type' => 'application/octet-stream']);
    }

    /**
     * The customer's transfer receipt, to compare with the bank. Its type was checked when it arrived.
     */
    public function receipt(LogoOrder $logoOrder): StreamedResponse
    {
        $disk = Storage::disk(config('printing.disk'));
        abort_if($logoOrder->receipt_path === null || ! $disk->exists($logoOrder->receipt_path), 404);

        return $disk->response($logoOrder->receipt_path, 'comprobante-'.$logoOrder->folio.'.'.pathinfo($logoOrder->receipt_path, PATHINFO_EXTENSION), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function video(Request $request, LogoOrder $logoOrder, int $render, string $format): BinaryFileResponse
    {
        /** @var LogoRender $render */
        $render = $logoOrder->renders()->whereIn('status', [LogoRenderStatus::Done, LogoRenderStatus::Review])->findOrFail($render);
        $path = $render->videos()[$format] ?? null;
        $disk = Storage::disk(config('printing.disk'));
        abort_if($path === null || ! $disk->exists($path), 404);

        $response = response()->file($disk->path($path), ['Content-Type' => 'video/mp4', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);

        return $request->boolean('download')
            ? $response->setContentDisposition('attachment', 'logo-'.($logoOrder->folio ?? $logoOrder->id)."-{$format}.mp4")
            : $response;
    }

    private function back(string $status, LogoOrder $order): RedirectResponse
    {
        return redirect()->to(route('operator.print-jobs.logos').'#l'.$order->id)->with('status', $status);
    }
}
