<?php

namespace App\Services\Bot;

use App\Enums\TranslationStatus;
use App\Exceptions\MediaRejected;
use App\Jobs\QuoteTranslation;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Translation;
use App\Models\TranslationFile;
use App\Services\Orders\OrderCollector;
use App\Services\Orders\OrderQuote;
use App\Services\Translations\TranslationDesk;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "Traducir al español" in the chat: takes the files, gives the price and waits for a yes.
 */
class TranslationConversation
{
    public const ACTIVITY = Business::MODULE_TRANSLATION;

    public const ACCEPT = 'translation-accept';

    public const CANCEL = 'translation-cancel';

    /** "Sí, mándamela": its tap reopens WhatsApp's 24-hour window. */
    public const KEEP = 'translation-keep';

    private const GOING = [TranslationStatus::AwaitingPayment, TranslationStatus::InProgress, TranslationStatus::Ready];

    public function __construct(private WhatsAppClient $whatsApp, private TranslationDesk $desk, private OrderCollector $collector) {}

    public function isWaiting(Customer $customer): bool
    {
        return Translation::draftFor($customer) !== null;
    }

    public function start(Business $business, Customer $customer): void
    {
        $this->forget($customer);
        $translation = $this->desk->open($business, $customer);

        $this->whatsApp->sendButtons(
            $business,
            $customer,
            'Mándame los documentos en inglés que quieres en español: PDF, Word o fotos. Cuando terminen de llegar te digo el precio. Cuesta '
                .OrderQuote::money((float) $translation->page_price).' por página y la impresión se cobra aparte.',
            [self::CANCEL => 'Cancelar'],
        );
    }

    /**
     * @throws MediaRejected when it cannot be read (the message is for the customer)
     * @throws RequestException when Meta could not hand over the file
     */
    public function addFile(Customer $customer, string $mediaId, ?string $filename): void
    {
        $translation = Translation::draftFor($customer);
        if ($translation === null || TranslationFile::where('wa_media_id', $mediaId)->exists()) {
            return;
        }
        $this->desk->addFile($translation, $this->collector->fetch($mediaId, $filename), $filename, $mediaId);

        QuoteTranslation::dispatch($translation->id)
            ->onQueue(config('whatsapp.queue'))
            ->delay(now()->addSeconds(config('whatsapp.collect_seconds')));
    }

    /**
     * Handle a text or a button. False when the message is not about a translation.
     */
    public function handle(Business $business, Customer $customer, string $input): bool
    {
        if (str_starts_with($input, TranslationDesk::PRINT_PREFIX)) {
            $this->print($business, $customer, (int) substr($input, strlen(TranslationDesk::PRINT_PREFIX)));

            return true;
        }

        $text = Str::of($input)->lower()->ascii()->squish()->trim(' .!?')->toString();
        $draft = Translation::draftFor($customer);
        if ($draft === null) {
            return $this->handleWithoutDraft($business, $customer, $input, $text);
        }

        if ($input === self::CANCEL || preg_match('/^(no|no gracias|ya no|cancelar?|cancela(lo|la)?)$/', $text) === 1) {
            $this->desk->cancel($draft);
            $this->whatsApp->sendText($business, $customer, 'Listo, no traduzco nada. Si quieres imprimir, mándame tus archivos.');

            return true;
        }
        if ($draft->files->isEmpty()) {
            if (self::asksToTranslate($text)) {
                $this->start($business, $customer);

                return true;
            }
            // They moved on to something else: their next files are to print again.
            $this->desk->cancel($draft);

            return false;
        }
        if ($draft->status === TranslationStatus::Collecting) {
            return true; // The price comes when the files stop arriving.
        }
        if ($input === self::ACCEPT || preg_match('/^(si|si,? traducir|si,? por favor|acepto|ok|va|dale|de acuerdo)$/', $text) === 1) {
            $this->desk->accept($draft);

            return true;
        }
        $this->quote($draft);

        return true;
    }

    public function quote(Translation $translation): void
    {
        $translation->update(['status' => TranslationStatus::Quoted, 'quoted_at' => now()]);
        $names = $translation->files->take(5)
            ->map(fn (TranslationFile $file): string => '• '.Str::limit($file->name, 60).' ('.$file->pagesText().')');
        if ($translation->files->count() > 5) {
            $names->push('• y '.($translation->files->count() - 5).' más');
        }

        $this->whatsApp->sendButtons(
            $translation->business,
            $translation->customer,
            "Traducción del inglés al español:\n".$names->implode("\n")
                ."\n\n".Translation::countPages($translation->pages()).' × '.OrderQuote::money((float) $translation->page_price)
                .' = *'.OrderQuote::money((float) $translation->total).'*. La impresión se cobra aparte.'
                ."\nSe paga completa antes de empezar y te la entregamos 1 día después."
                ."\n\nAntes de aceptar:"
                ."\n• No es una traducción oficial; para trámites pueden pedirte un perito traductor."
                ."\n• Usamos Claude, un servicio de inteligencia artificial, y tu documento se sube ahí."
                ."\n• Confirmas que tienes permiso para traducirlo.",
            [self::ACCEPT => 'Sí, traducir', self::CANCEL => 'Cancelar'],
        );
    }

    /**
     * Words of someone who wants something in Spanish. The text comes in lowercase without accents.
     */
    public static function asksToTranslate(string $text): bool
    {
        return preg_match('/\b(traducir\w*|traduc(en|es|e|eme|elo)|traduzca[ns]?|traduccion(es)?)\b/', $text) === 1;
    }

    /**
     * "¿Cómo vas?", "¿ya está?", "¿y mi archivo?": only about a translation when they have one going.
     */
    public static function asksHowItGoes(string $text): bool
    {
        return preg_match('/\b(imprim\w*|impresion(es)?|copias?)\b/', $text) !== 1
            && preg_match('/\b(como (vas?|van)|ya (esta|estan|estara|quedo|quedaron|mero|termin\w+|la tienes?|la tienen)|mi (archivo|documento|libro|manual)|cuando (esta|estara|queda|me la)|cuanto (le )?falta)\b/', $text) === 1;
    }

    public function forget(Customer $customer): void
    {
        $draft = Translation::draftFor($customer);
        if ($draft !== null) {
            $this->desk->cancel($draft);
        }
    }

    private function handleWithoutDraft(Business $business, Customer $customer, string $input, string $text): bool
    {
        if (in_array($input, [self::ACCEPT, self::CANCEL], true)) {
            $this->whatsApp->sendText($business, $customer, 'Esa cotización ya no está activa. Si quieres una traducción, escribe: traducir');

            return true;
        }
        $asksHowItGoes = $input === self::KEEP || self::asksHowItGoes($text);
        if (! $asksHowItGoes && ! self::asksToTranslate($text)) {
            return false;
        }

        // Their message let the bot write again and the translation just went out: that is the answer.
        $asksForNew = $input !== self::KEEP && preg_match('/\b(traducir\w*|otra|nueva)\b/', $text) === 1;
        if (! $asksForNew && Translation::query()->where('customer_id', $customer->id)->where('delivered_at', '>=', now()->subMinute())->exists()) {
            return true;
        }

        // "¿Ya está mi traducción?" is about the one going, not a new one.
        $current = $asksForNew ? null : Translation::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', self::GOING)
            ->with(['provider', 'business'])
            ->latest('id')
            ->first();
        if ($current !== null) {
            if ($current->status === TranslationStatus::AwaitingPayment) {
                $this->desk->paymentLink($current);
            }
            $this->whatsApp->sendText($business, $customer, match ($current->status) {
                TranslationStatus::AwaitingPayment => $current->receipt_at !== null
                    ? "Ya tengo tu comprobante de la traducción *{$current->folio}*. En cuanto confirmemos el depósito te aviso y empezamos."
                    : "Tu traducción *{$current->folio}* espera tu pago.\n\n".TranslationDesk::paymentText($current),
                TranslationStatus::InProgress => $current->isLate()
                    ? "Tu traducción *{$current->folio}* está por terminarse. Te la mando por aquí en cuanto quede."
                    : "Tu traducción *{$current->folio}* sigue en proceso. Te la entregamos a más tardar ".TranslationDesk::when($current->due_at).'. Te la mando por aquí en cuanto quede.',
                default => "Tu traducción *{$current->folio}* ya está lista. Pídela en el mostrador con tu folio.",
            });

            return true;
        }
        if ($input === self::KEEP) {
            $this->whatsApp->sendText($business, $customer, 'Esa traducción ya te la entregamos. Si no la encuentras, pídela en el mostrador con tu folio.');

            return true;
        }
        if ($asksHowItGoes && ! self::asksToTranslate($text) || ! $business->offersTo(Business::MODULE_TRANSLATION, $customer)) {
            return false;
        }
        $this->start($business, $customer);

        return true;
    }

    /**
     * The translated PDFs become a normal print order at the shop where the customer picks up.
     */
    private function print(Business $business, Customer $customer, int $id): void
    {
        $translation = Translation::with('files')->where('customer_id', $customer->id)->where('status', TranslationStatus::Delivered)->find($id);
        if ($translation === null || $translation->files_deleted_at !== null) {
            $this->whatsApp->sendText($business, $customer, 'Ya no tengo guardada esa traducción. Mándame el PDF y te la imprimo.');

            return;
        }
        $this->forget($customer);
        try {
            foreach ($translation->files as $file) {
                $pdf = (string) Storage::disk(config('printing.disk'))->get((string) $file->result_path);
                $this->collector->addDocument($business, $customer, $pdf, $file->resultName());
            }
            $this->whatsApp->sendText($business, $customer, 'Va. En un momento te pregunto cómo la quieres impresa.');
        } catch (MediaRejected $e) {
            $this->whatsApp->sendText($business, $customer, $e->getMessage());
        }
    }
}
