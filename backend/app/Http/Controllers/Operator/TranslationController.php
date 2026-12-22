<?php

namespace App\Http\Controllers\Operator;

use App\Enums\TranslationStatus;
use App\Exceptions\MediaRejected;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Translation;
use App\Models\TranslationFile;
use App\Services\Documents\PreparedFile;
use App\Services\Documents\UploadPreparer;
use App\Services\Translations\TranslationDesk;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Traducciones": the shop that translates charges, downloads the originals and uploads the
 * translations; the shops it serves register orders and print the result.
 */
class TranslationController extends Controller
{
    private const MAX_FILES = 10;

    /** Finished ones listed at the end. */
    private const HISTORY = 30;

    public function index(Business $business): View
    {
        $list = fn (TranslationStatus ...$statuses): Collection => Translation::query()
            ->visibleTo($business)
            ->whereIn('status', $statuses)
            ->whereNotNull('folio')
            ->with(['files', 'customer', 'business', 'provider'])
            ->get();

        $month = now(config('printing.display_timezone'))->startOfMonth()->utc();
        $paid = Translation::query()->where('provider_id', $business->id)->where('paid_at', '>=', $month);

        return view('operator.translations.index', [
            'business' => $business,
            'groups' => [
                'Por traducir' => $list(TranslationStatus::InProgress)->sortBy('due_at'),
                'Por pagar' => $list(TranslationStatus::AwaitingPayment)->sortByDesc('accepted_at'),
                'Listas, sin entregar' => $list(TranslationStatus::Ready)->sortBy('ready_at'),
                'Últimas terminadas' => $list(TranslationStatus::Delivered, TranslationStatus::Cancelled)->sortByDesc('updated_at')->take(self::HISTORY),
            ],
            'translates' => ! $business->isHosted(),
            'monthTotal' => (float) (clone $paid)->sum('total'),
            'monthCount' => (clone $paid)->count(),
            'monthWays' => Translation::paidByWay($paid, 'total'),
            'pagePrice' => (float) $business->sender()->price_translation,
            'maxFiles' => self::MAX_FILES,
        ]);
    }

    /**
     * A customer who brings the files to the counter.
     */
    public function store(Request $request, Business $business, TranslationDesk $desk, UploadPreparer $uploads): RedirectResponse
    {
        abort_unless($business->translates(), 404);
        $request->merge(['phone' => Customer::normalizePhone((string) $request->input('phone')) ?? $request->input('phone')]);
        $data = $request->validateWithBag('order', [
            'name' => ['nullable', 'string', 'max:60'],
            'phone' => ['required', 'digits:10'],
            'files' => ['required', 'array', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'max:'.config('printing.max_upload_kb')],
            'informed' => ['accepted'],
        ], [
            'phone.*' => 'Escribe su celular a 10 dígitos.',
            'files.required' => 'Elige los documentos a traducir.',
            'files.max' => 'Sube máximo '.self::MAX_FILES.' archivos por pedido.',
            'files.*' => 'Ese archivo no se pudo subir; revisa que pese menos de '.intdiv((int) config('printing.max_upload_kb'), 1024).' MB.',
            'informed.accepted' => 'Díselo al cliente y marca la casilla.',
        ]);

        /** @var list<UploadedFile> $files */
        $files = array_values($request->file('files'));
        $prepared = array_map(fn (UploadedFile $file): PreparedFile => $this->prepare($uploads, $file, 'files', 'order'), $files);

        // The customer belongs to the shop whose bot talks to them.
        $customer = $business->sender()->customers()->firstOrCreate(['phone' => $data['phone']]);
        if ($customer->profile_name === null && filled($data['name'] ?? null)) {
            $customer->update(['profile_name' => trim($data['name'])]);
        }

        if ($customer->pickup_chosen_at === null) {
            $customer->choosePickup($business->sender(), $business);
        }

        $translation = $desk->open($business, $customer);
        foreach ($prepared as $i => $file) {
            $desk->addFile($translation, $file, $files[$i]->getClientOriginalName());
        }
        $desk->accept($translation->load(['business', 'provider', 'customer', 'files']));

        return $this->back("Traducción {$translation->folio} registrada.", $translation);
    }

    public function paid(Request $request, Business $business, Translation $translation, TranslationDesk $desk): RedirectResponse
    {
        $this->onlyProvider($business, $translation);
        $paid = $desk->markPaid($translation, $request->input('via') === Translation::VIA_TRANSFER ? Translation::VIA_TRANSFER : Translation::VIA_COUNTER);

        return $this->back($paid
            ? "Pago de {$translation->folio} registrado. Entrégala a más tardar ".TranslationDesk::when($translation->due_at).'.'
            : "La traducción {$translation->folio} ya estaba pagada o cancelada.", $translation);
    }

    /**
     * Upload the translated documents; with all of them in, the customer gets them.
     */
    public function finish(Request $request, Business $business, Translation $translation, TranslationDesk $desk, UploadPreparer $uploads): RedirectResponse
    {
        $this->onlyProvider($business, $translation);
        abort_unless(in_array($translation->status, [TranslationStatus::InProgress, TranslationStatus::Ready, TranslationStatus::Delivered], true) && $translation->files_deleted_at === null, 409);
        $bag = "translation{$translation->id}";
        $request->validateWithBag($bag, ['results' => ['required', 'array'], 'results.*' => ['file', 'max:'.config('printing.max_upload_kb')]], [
            'results.required' => 'Elige el archivo en español.',
            'results.*' => 'Ese archivo no se pudo subir; revisa que pese menos de '.intdiv((int) config('printing.max_upload_kb'), 1024).' MB.',
        ]);

        $pdfs = [];
        foreach ($translation->files as $file) {
            $upload = $request->file("results.{$file->id}");
            if ($upload instanceof UploadedFile) {
                $prepared = $this->prepare($uploads, $upload, 'results', $bag);
                $pdfs[$file->id] = $prepared->pdf ?? throw $this->rejected('Sube la traducción en PDF o Word.', 'results', $bag);
            } elseif ($file->result_path === null) {
                throw $this->rejected("Falta la traducción de {$file->name}.", 'results', $bag);
            }
        }

        $sent = $desk->finish($translation, $pdfs);

        return $this->back($sent
            ? "Traducción {$translation->folio} enviada al cliente por WhatsApp."
            : "Traducción {$translation->folio} guardada, pero WhatsApp no deja escribirle ahora (pasaron más de 24 horas desde su último mensaje, o no ha usado el bot). Avísale con el botón «Avisarle por WhatsApp».", $translation);
    }

    public function delivered(Business $business, Translation $translation): RedirectResponse
    {
        abort_unless($translation->status === TranslationStatus::Ready, 409);
        $translation->update(['status' => TranslationStatus::Delivered, 'delivered_at' => now()]);

        return $this->back("Traducción {$translation->folio} entregada.", $translation);
    }

    public function cancel(Business $business, Translation $translation, TranslationDesk $desk): RedirectResponse
    {
        $this->onlyProvider($business, $translation);
        // A paid one needs a refund first, and that is for a person to settle.
        abort_unless($translation->status === TranslationStatus::AwaitingPayment, 409);
        $desk->cancel($translation);

        return $this->back("Traducción {$translation->folio} cancelada.", $translation);
    }

    public function original(Business $business, Translation $translation, int $file): StreamedResponse
    {
        $this->onlyProvider($business, $translation);
        $file = $translation->files()->findOrFail($file);

        return $this->download($translation, $file->path, $file->name);
    }

    /**
     * The customer's transfer receipt, to compare with the bank. Its type was checked when it arrived.
     */
    public function receipt(Business $business, Translation $translation): StreamedResponse
    {
        $this->onlyProvider($business, $translation);
        $disk = Storage::disk(config('printing.disk'));
        abort_if($translation->receipt_path === null || ! $disk->exists($translation->receipt_path), 404);

        return $disk->response($translation->receipt_path, 'comprobante-'.$translation->folio.'.'.pathinfo($translation->receipt_path, PATHINFO_EXTENSION), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function result(Translation $translation, int $file): StreamedResponse
    {
        /** @var TranslationFile $file */
        $file = $translation->files()->whereNotNull('result_path')->findOrFail($file);

        return $this->download($translation, (string) $file->result_path, $file->resultName());
    }

    private function download(Translation $translation, string $path, string $name): StreamedResponse
    {
        $disk = Storage::disk(config('printing.disk'));
        abort_if($translation->files_deleted_at !== null || ! $disk->exists($path), 404);

        return $disk->download($path, str_replace(['/', '\\', '%'], '-', $name), ['Cache-Control' => 'private, no-store', 'Content-Type' => 'application/octet-stream']);
    }

    private function onlyProvider(Business $business, Translation $translation): void
    {
        abort_unless($translation->isProvider($business), 404);
    }

    private function prepare(UploadPreparer $uploads, UploadedFile $file, string $field, string $bag): PreparedFile
    {
        try {
            return $uploads->prepareFile($file);
        } catch (MediaRejected $e) {
            throw $this->rejected($file->getClientOriginalName().': '.$e->getMessage(), $field, $bag);
        }
    }

    private function rejected(string $message, string $field, string $bag): ValidationException
    {
        return ValidationException::withMessages([$field => $message])->errorBag($bag);
    }

    private function back(string $status, Translation $translation): RedirectResponse
    {
        return redirect()->to(route('operator.print-jobs.translations').'#t'.$translation->id)->with('status', $status);
    }
}
