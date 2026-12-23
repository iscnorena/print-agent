<?php

namespace App\Services\Translations;

use App\Enums\Sticker;
use App\Enums\TranslationStatus;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Translation;
use App\Models\TranslationFile;
use App\Services\Alerts\TelegramClient;
use App\Services\Bot\Stickers;
use App\Services\Documents\PreparedFile;
use App\Services\Orders\OrderQuote;
use App\Services\Payments\OnlinePayments;
use App\Services\Payments\PaymentText;
use App\Services\Payments\TransferReceipts;
use App\Services\WhatsApp\WhatsAppClient;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The life of a translation, whatever the channel: files, acceptance, payment and delivery.
 */
class TranslationDesk
{
    /** Days an accepted translation waits for its payment. */
    public const PAYMENT_DAYS = 7;

    /** The customer's own message is what lets the bot write to them a day later. */
    private const ASK_US = 'Ese día escríbeme *¿cómo vas?* y te la mando por aquí en cuanto esté lista.';

    /** Button that turns a finished translation into a print order. */
    public const PRINT_PREFIX = 'translation-print:';

    public function __construct(
        private OnlinePayments $payments,
        private WhatsAppClient $whatsApp,
        private TelegramClient $telegram,
        private Stickers $stickers,
    ) {}

    public function open(Business $shop, Customer $customer): Translation
    {
        $provider = $shop->sender();

        return Translation::create([
            'business_id' => $shop->id,
            'provider_id' => $provider->id,
            'customer_id' => $customer->id,
            'status' => TranslationStatus::Collecting,
            'page_price' => $provider->price_translation ?? 1,
        ]);
    }

    public function addFile(Translation $translation, PreparedFile $file, ?string $name, ?string $mediaId = null): TranslationFile
    {
        $name = trim(basename(str_replace('\\', '/', (string) $name))) ?: 'Foto '.($translation->files()->count() + 1).'.'.$file->extension;
        $path = $translation->storageDir().'/'.Str::uuid().'.'.$file->extension;
        Storage::disk(config('printing.disk'))->put($path, $file->contents);

        $added = $translation->files()->create(['name' => mb_substr($name, -200), 'path' => $path, 'pages' => $file->pages, 'wa_media_id' => $mediaId]);
        $translation->load('files');
        $translation->update([
            'status' => TranslationStatus::Collecting,
            'last_file_at' => now(),
            'total' => round($translation->pages() * (float) $translation->page_price, 2),
        ]);

        return $added;
    }

    /**
     * The customer accepted the price: folio, payment link, and a notice for the provider.
     */
    public function accept(Translation $translation): void
    {
        $phone = (string) $translation->customer->phone;
        $translation->update([
            'folio' => 'T'.$translation->id.($phone !== '' ? '-'.substr($phone, -4) : ''),
            'status' => TranslationStatus::AwaitingPayment,
            'accepted_at' => now(),
        ]);
        $this->paymentLink($translation);

        $this->tellProvider($translation, 'Nueva traducción, falta que la paguen');
        $this->tellCustomer($translation, "Tu folio de traducción es *{$translation->folio}*.\n\n".self::paymentText($translation));
    }

    /**
     * The link to pay online, made again when the one the customer had expired.
     */
    public function paymentLink(Translation $translation): ?string
    {
        TransferReceipts::customerPays($translation->customer);

        return $this->payments->link($translation, "Traducción {$translation->folio}");
    }

    public static function paymentText(Translation $translation): string
    {
        return PaymentText::for($translation)
            ."\n\nTe la entregamos 1 día después de tu pago. ".self::ASK_US;
    }

    /**
     * The customer sent a transfer's receipt: whoever charges looks for the deposit.
     */
    public function tellReceipt(Translation $translation): void
    {
        $this->tellProvider($translation, 'Llegó el comprobante de una transferencia de una traducción. Busca el depósito en tu banco antes de marcar el pago');
    }

    /**
     * Record the payment once. An online one that has no translation waiting for it is for a person to see.
     */
    public function markPaid(Translation $translation, string $via, ?string $reference = null): bool
    {
        [$paid, $unexpected] = DB::transaction(function () use ($translation, $via, $reference): array {
            $online = $via === Translation::VIA_MERCADO_PAGO;
            $current = Translation::query()->lockForUpdate()->findOrFail($translation->id);
            if ($current->paid_at !== null) {
                return [false, $online && $current->payment_reference !== $reference];
            }
            // An online payment may arrive after the order was cancelled: it goes on if the files are still here.
            $revives = $online && $current->status === TranslationStatus::Cancelled && $current->accepted_at !== null && $current->files_deleted_at === null;
            if ($current->status !== TranslationStatus::AwaitingPayment && ! $revives) {
                return [false, $online];
            }
            $current->update([
                'status' => TranslationStatus::InProgress,
                'paid_at' => now(),
                'paid_via' => $via,
                'payment_reference' => $reference,
                'due_at' => now()->addHours(Translation::DUE_HOURS),
                'cancelled_at' => null,
            ]);

            return [true, false];
        });
        $translation->refresh();

        if ($paid) {
            $this->tellCustomer($translation, "Recibimos tu pago de la traducción *{$translation->folio}*. Te la entregamos a más tardar ".self::when($translation->due_at).'. '.self::ASK_US, Sticker::Paid);
            if ($via === Translation::VIA_MERCADO_PAGO) {
                $this->tellProvider($translation, 'Pagaron en línea, ya puedes traducir');
            }
        } elseif ($unexpected) {
            $this->tellProvider($translation, "Llegó un pago en línea ({$reference}) de una traducción ya pagada o cancelada. Revísalo en Mercado Pago");
        }

        return $paid;
    }

    /**
     * Keep the translated PDFs, by file id, and send them to the customer.
     *
     * @param  array<int, string>  $pdfs
     * @return bool whether the customer got them by WhatsApp
     */
    public function finish(Translation $translation, array $pdfs): bool
    {
        $disk = Storage::disk(config('printing.disk'));
        foreach ($translation->files as $file) {
            if (! isset($pdfs[$file->id])) {
                continue;
            }
            $old = $file->result_path;
            $path = $translation->storageDir().'/'.Str::uuid().'-es.pdf';
            $disk->put($path, $pdfs[$file->id]);
            $file->update(['result_path' => $path]);
            if ($old !== null) {
                $disk->delete($old);
            }
        }
        $translation->update(['status' => TranslationStatus::Ready, 'ready_at' => now(), 'delivered_at' => null]);

        return $this->deliver($translation);
    }

    /**
     * Send the translated PDFs by WhatsApp. False when they could not go: WhatsApp only lets a shop
     * write within 24 hours of the customer's last message, so it waits for their next one.
     */
    public function deliver(Translation $translation): bool
    {
        $translation->loadMissing(['files', 'business', 'customer']);
        if (! $this->whatsApp->withinServiceWindow($translation->business, $translation->customer)) {
            return false;
        }

        try {
            foreach ($translation->files as $file) {
                $pdf = (string) Storage::disk(config('printing.disk'))->get((string) $file->result_path);
                $media = $this->whatsApp->uploadMedia($translation->business, $pdf, 'traduccion.pdf', 'application/pdf');
                if ($this->whatsApp->sendDocument($translation->business, $translation->customer, $media, $file->resultName()) === null) {
                    return false;
                }
            }
        } catch (RequestException|ConnectionException $e) {
            logger()->error('WhatsApp: could not deliver a translation', ['translation_id' => $translation->id, 'error' => $e->getMessage()]);

            return false;
        }

        $translation->update(['status' => TranslationStatus::Delivered, 'delivered_at' => now()]);
        $this->whatsApp->sendButtons(
            $translation->business,
            $translation->customer,
            "Aquí está tu traducción *{$translation->folio}*. ¿Quieres imprimirla para recoger en {$translation->business->pickupPlace()}? La impresión se paga ahí, aparte.",
            [self::PRINT_PREFIX.$translation->id => 'Imprimir'],
        );

        return true;
    }

    /**
     * Translations that were ready while WhatsApp did not let us write: the customer just did.
     */
    public function deliverPending(Customer $customer): void
    {
        Translation::query()
            ->where('customer_id', $customer->id)
            ->where('status', TranslationStatus::Ready)
            ->get()
            ->each(function (Translation $translation): void {
                $this->deliver($translation);
            });
    }

    public function cancel(Translation $translation): void
    {
        $translation->update(['status' => TranslationStatus::Cancelled, 'cancelled_at' => now()]);
    }

    public function deleteFiles(Translation $translation): void
    {
        Storage::disk(config('printing.disk'))->deleteDirectory($translation->storageDir());
        $translation->update(['files_deleted_at' => now()]);
    }

    /**
     * "mañana sábado 19 a las 5:30 pm".
     */
    public static function when(DateTimeInterface $at): string
    {
        $local = now()->setTimestamp($at->getTimestamp())->timezone(config('printing.display_timezone'))->locale('es');
        $day = $local->isToday() ? 'hoy ' : ($local->isTomorrow() ? 'mañana ' : 'el ');

        return $day.$local->translatedFormat('l j').' a las '.$local->format('g:i a');
    }

    private function tellCustomer(Translation $translation, string $text, ?Sticker $sticker = null): void
    {
        if ($this->whatsApp->withinServiceWindow($translation->business, $translation->customer)) {
            $this->whatsApp->sendText($translation->business, $translation->customer, $text);
            if ($sticker !== null) {
                $this->stickers->send($translation->business, $translation->customer, $sticker);
            }
        }
    }

    private function tellProvider(Translation $translation, string $title): void
    {
        if (! $this->telegram->enabled()) {
            return;
        }
        $text = "{$title}\nFolio {$translation->folio} · ".Translation::countPages($translation->pages()).' · '.OrderQuote::money((float) $translation->total)
            .($translation->business_id !== $translation->provider_id ? "\nPedida en {$translation->business->name}" : '')
            ."\n\n".$translation->provider->url('/print/translations');
        foreach ($translation->provider->telegram_chat_ids ?? [] as $chat) {
            $this->telegram->send($chat, $text);
        }
    }
}
