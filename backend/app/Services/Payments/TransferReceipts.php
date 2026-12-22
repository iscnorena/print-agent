<?php

namespace App\Services\Payments;

use App\Enums\OrderStatus;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\Customer;
use App\Models\LogoOrder;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\Translation;
use App\Services\Logos\LogoDesk;
use App\Services\Orders\OrderCollector;
use App\Services\Translations\TranslationDesk;
use App\Services\WhatsApp\WhatsAppClient;
use finfo;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The receipts customers send after a bank transfer. One never pays anything by itself: a person
 * sees the deposit in the bank first, because a picture can be made up.
 */
class TransferReceipts
{
    /** Button for a file taken as a receipt that was to print. Followed by the order's reference. */
    public const TO_PRINT = 'receipt-to-print:';

    /** "Quiero imprimir": the files that follow are not receipts, for this long. */
    private const PRINTING_HOURS = 2;

    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    public function __construct(
        private WhatsAppClient $whatsApp,
        private OrderCollector $collector,
        private TranslationDesk $translations,
        private LogoDesk $logos,
    ) {}

    /**
     * The customer said they want to print, so their next files are for that.
     */
    public static function customerPrints(Customer $customer): void
    {
        Cache::put("customer-prints:{$customer->id}", true, now()->addHours(self::PRINTING_HOURS));
    }

    /**
     * The customer was just told how to pay, so the next picture may be the receipt.
     */
    public static function customerPays(Customer $customer): void
    {
        Cache::forget("customer-prints:{$customer->id}");
    }

    /**
     * The order whose receipt this message brings, or null when the file is for something else. Only the
     * first picture or PDF counts, unless its text says what it is, so printing goes on as always.
     *
     * @param  array<string, mixed>  $message
     */
    public function orderFor(Customer $customer, array $message): Translation|LogoOrder|null
    {
        $type = $message['type'] ?? null;
        $file = $message[$type] ?? [];
        if ($type !== 'image' && ! ($type === 'document' && isset(self::EXTENSIONS[$file['mime_type'] ?? '']))) {
            return null;
        }
        $waiting = collect([
            Translation::query()->where('customer_id', $customer->id)->where('status', Translation::statusToPay())->latest('id')->with(['business', 'provider', 'customer', 'files'])->get(),
            LogoOrder::query()->where('customer_id', $customer->id)->where('status', LogoOrder::statusToPay())->latest('id')->with(['business', 'provider', 'customer'])->get(),
        ])->flatten(1)
            ->filter(fn (Translation|LogoOrder $order): bool => $order->provider->acceptsTransfers())
            ->sortByDesc('accepted_at');
        if ($waiting->isEmpty()) {
            return null;
        }

        $pending = $waiting->firstWhere('receipt_at', null);
        if (preg_match('/\b(comprobante|transferencia|transferi|deposit\w*|pague|pago)\b/', Str::of((string) ($file['caption'] ?? ''))->lower()->ascii()->toString()) === 1) {
            return $pending ?? $waiting->first();
        }
        $printing = Cache::has("customer-prints:{$customer->id}")
            || in_array(Order::openFor($customer)?->status, [OrderStatus::Collecting, OrderStatus::Quoting], true);

        return $printing ? null : $pending;
    }

    /**
     * Keep the receipt for a person to check, and tell both sides.
     *
     * @throws MediaRejected
     * @throws RequestException
     */
    public function keep(Business $business, Translation|LogoOrder $payable, string $mediaId): void
    {
        $maxKb = (int) config('whatsapp.max_media_kb');
        $info = $this->whatsApp->mediaInfo($mediaId);
        if ($info['size'] > $maxKb * 1024) {
            throw MediaRejected::tooLarge($maxKb);
        }
        $contents = $this->whatsApp->download($info['url']);
        if (strlen($contents) > $maxKb * 1024) {
            throw MediaRejected::tooLarge($maxKb);
        }
        // What the file is, not what it says it is: the counter opens it in the browser.
        $extension = self::EXTENSIONS[(new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: ''] ?? throw MediaRejected::unsupported();

        $disk = Storage::disk(config('printing.disk'));
        $old = $payable->receipt_path;
        $path = $payable->storageDir().'/'.Str::uuid().'-comprobante.'.$extension;
        $disk->put($path, $contents);
        $payable->update(['receipt_path' => $path, 'receipt_media_id' => $mediaId, 'receipt_at' => now()]);
        if ($old !== null) {
            $disk->delete($old);
        }
        OnlinePayments::record($payable, PaymentEvent::RECEIPT, null, $payable->amountDue());

        $payable instanceof LogoOrder ? $this->logos->tellReceipt($payable) : $this->translations->tellReceipt($payable);
        $this->whatsApp->sendButtons(
            $business,
            $payable->customer,
            "Recibí tu comprobante de *{$payable->folio}*. En cuanto confirmemos el depósito te aviso.\n\nSi ese archivo era para imprimir, toca el botón.",
            [self::TO_PRINT.$payable->paymentReference() => 'Es para imprimir'],
        );
    }

    /**
     * It was not a receipt: put the file in the customer's order to print, as if it had just arrived.
     *
     * @throws MediaRejected
     * @throws RequestException
     */
    public function toPrint(Business $shop, Customer $customer, string $button): void
    {
        $payable = OnlinePayments::payableFor(Str::after($button, self::TO_PRINT));
        self::customerPrints($customer);
        if ($payable === null || $payable->customer_id !== $customer->id || $payable->receipt_media_id === null || $payable->paid_at !== null) {
            return;
        }

        $this->collector->addWhatsAppFile($shop, $customer, $payable->receipt_media_id, null);
        $path = $payable->receipt_path;
        $payable->update(['receipt_path' => null, 'receipt_media_id' => null, 'receipt_at' => null]);
        Storage::disk(config('printing.disk'))->delete((string) $path);
        OnlinePayments::record($payable, PaymentEvent::NOT_RECEIPT, null);
    }
}
