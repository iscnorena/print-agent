<?php

namespace App\Services\Orders;

use App\Enums\Channel;
use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Exceptions\MediaRejected;
use App\Jobs\SummarizeOrder;
use App\Models\BankImage;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderFile;
use App\Services\Documents\FilePreparer;
use App\Services\Documents\PreparedFile;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Puts the files a customer sends into their open order (or a new one), so
 * several files in a row become one order with one reply.
 */
class OrderCollector
{
    public function __construct(private WhatsAppClient $whatsApp, private FilePreparer $files) {}

    /**
     * Download a file the customer sent by WhatsApp and add it to their order.
     *
     * @throws MediaRejected when the bot cannot accept it (the message is for the customer)
     * @throws RequestException when Meta could not hand over the file
     */
    public function addWhatsAppFile(Business $business, Customer $customer, string $mediaId, ?string $filename): OrderFile
    {
        $existing = OrderFile::firstWhere('wa_media_id', $mediaId);
        if ($existing !== null) {
            return $existing;
        }

        $location = $business->locationForCustomerUploads() ?? throw MediaRejected::businessNotReady();

        return $this->add($business, $customer, $location, $this->fetch($mediaId, $filename), $filename, $mediaId);
    }

    /**
     * Download a file the customer sent by WhatsApp and get it ready to keep.
     *
     * @throws MediaRejected when the bot cannot accept it (the message is for the customer)
     * @throws RequestException when Meta could not hand over the file
     */
    public function fetch(string $mediaId, ?string $filename): PreparedFile
    {
        $maxBytes = config('whatsapp.max_media_kb') * 1024;

        $info = $this->whatsApp->mediaInfo($mediaId);
        if (OrderFileKind::fromMime($info['mime'], $filename) === null) {
            throw MediaRejected::unsupported();
        }
        if ($info['size'] > $maxBytes) {
            throw MediaRejected::tooLarge(config('whatsapp.max_media_kb'));
        }

        $contents = $this->whatsApp->download($info['url']);
        if (strlen($contents) > $maxBytes) {
            throw MediaRejected::tooLarge(config('whatsapp.max_media_kb'));
        }

        return $this->files->prepare($contents, $info['mime'], $filename);
    }

    /**
     * Add a PDF the bot made for the customer (a monograph) to their order.
     *
     * @throws MediaRejected
     */
    public function addDocument(Business $business, Customer $customer, string $pdf, string $filename): OrderFile
    {
        $location = $business->locationForCustomerUploads() ?? throw MediaRejected::businessNotReady();

        return $this->add($business, $customer, $location, $this->files->prepare($pdf, 'application/pdf', $filename), $filename, null);
    }

    /**
     * Add an image the customer chose in the image search to their order, as a photo.
     *
     * @throws MediaRejected
     */
    public function addBankImage(Business $business, Customer $customer, BankImage $image, string $filename): OrderFile
    {
        $location = $business->locationForCustomerUploads() ?? throw MediaRejected::businessNotReady();
        $contents = (string) Storage::disk(config('printing.disk'))->get($image->path);

        return $this->add($business, $customer, $location, $this->files->prepare($contents, 'image/jpeg', $filename), $filename, null, fromImageSearch: true);
    }

    /**
     * Keep a prepared file in the customer's open order (or a new one) and answer once files stop arriving.
     */
    private function add(Business $business, Customer $customer, Location $location, PreparedFile $prepared, ?string $filename, ?string $mediaId, bool $fromImageSearch = false): OrderFile
    {
        $file = DB::transaction(function () use ($business, $customer, $location, $prepared, $filename, $mediaId, $fromImageSearch): OrderFile {
            $order = Order::openFor($customer) ?? Order::create([
                'business_id' => $business->id,
                'location_id' => $location->id,
                'customer_id' => $customer->id,
                'channel' => Channel::WhatsApp,
                'status' => OrderStatus::Collecting,
            ]);

            $name = $order->storageDir().'/'.Str::uuid();
            $path = "{$name}.{$prepared->extension}";
            Storage::disk(config('printing.disk'))->put($path, $prepared->contents);
            $pdfPath = null;
            // Word and the like, and pages that were not letter, print from their own PDF;
            // the original stays for the counter.
            if ($prepared->isConverted()) {
                $pdfPath = "{$name}-carta.pdf";
                Storage::disk(config('printing.disk'))->put($pdfPath, (string) $prepared->pdf);
            }

            // A file that arrives while the bot is asking questions (or after the
            // customer went quiet) reopens collection.
            $order->update([
                'status' => OrderStatus::Collecting,
                'last_file_at' => now(),
                'last_message_at' => now(),
                'abandoned_at' => null,
            ]);

            return $order->files()->create([
                'kind' => $prepared->kind,
                'from_image_search' => $fromImageSearch,
                'original_name' => $filename !== null ? mb_substr(basename($filename), 0, 255) : null,
                'mime' => mb_substr($prepared->mime, 0, 100),
                'size_bytes' => strlen($prepared->contents),
                'path' => $path,
                'pdf_path' => $pdfPath,
                'wa_media_id' => $mediaId,
                'pages' => $prepared->pages,
                'page_color_areas' => $prepared->areas,
                'page_size' => $prepared->pageSize,
                'width' => $prepared->width,
                'height' => $prepared->height,
            ]);
        });

        SummarizeOrder::dispatch($file->order_id)
            ->onQueue(config('whatsapp.queue'))
            ->delay(now()->addSeconds(config('whatsapp.collect_seconds')));

        return $file;
    }
}
