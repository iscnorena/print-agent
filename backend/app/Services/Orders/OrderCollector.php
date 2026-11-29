<?php

namespace App\Services\Orders;

use App\Enums\Channel;
use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Exceptions\MediaRejected;
use App\Jobs\SummarizeOrder;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderFile;
use App\Services\Documents\PdfTools;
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
    public function __construct(private WhatsAppClient $whatsApp, private PdfTools $pdfTools) {}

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
        $maxBytes = config('whatsapp.max_media_kb') * 1024;

        $info = $this->whatsApp->mediaInfo($mediaId);
        $kind = OrderFileKind::fromMime($info['mime']) ?? throw MediaRejected::unsupported();
        if ($info['size'] > $maxBytes) {
            throw MediaRejected::tooLarge(config('whatsapp.max_media_kb'));
        }

        $contents = $this->whatsApp->download($info['url']);
        if (strlen($contents) > $maxBytes) {
            throw MediaRejected::tooLarge(config('whatsapp.max_media_kb'));
        }
        if (! self::looksLike($kind, $contents)) {
            throw MediaRejected::damaged();
        }

        [$pages, $areas] = $kind === OrderFileKind::Pdf ? $this->analyse($contents) : [1, null];

        $file = DB::transaction(function () use ($business, $customer, $location, $kind, $info, $contents, $filename, $mediaId, $pages, $areas): OrderFile {
            $order = Order::openFor($customer) ?? Order::create([
                'business_id' => $business->id,
                'location_id' => $location->id,
                'customer_id' => $customer->id,
                'channel' => Channel::WhatsApp,
                'status' => OrderStatus::Collecting,
            ]);

            $path = $order->storageDir().'/'.Str::uuid().'.'.$kind->extension($info['mime']);
            Storage::disk(config('printing.disk'))->put($path, $contents);

            // A file that arrives while the bot is asking questions (or after the
            // customer went quiet) reopens collection.
            $order->update([
                'status' => OrderStatus::Collecting,
                'last_file_at' => now(),
                'last_message_at' => now(),
                'abandoned_at' => null,
            ]);

            return $order->files()->create([
                'kind' => $kind,
                'original_name' => $filename !== null ? mb_substr(basename($filename), 0, 255) : null,
                'mime' => mb_substr($info['mime'], 0, 100),
                'size_bytes' => strlen($contents),
                'path' => $path,
                'wa_media_id' => $mediaId,
                'pages' => $pages,
                'page_color_areas' => $areas,
            ]);
        });

        SummarizeOrder::dispatch($file->order_id)
            ->onQueue(config('whatsapp.queue'))
            ->delay(now()->addSeconds(config('whatsapp.collect_seconds')));

        return $file;
    }

    /**
     * Page count and color share of each page of a PDF.
     *
     * @return array{int, list<float>}
     *
     * @throws MediaRejected when it is damaged or has a password
     */
    private function analyse(string $pdf): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'order-pdf-');
        file_put_contents($path, $pdf);

        try {
            return [$this->pdfTools->pageCount($path), $this->pdfTools->colorAreas($path)];
        } finally {
            @unlink($path);
        }
    }

    /**
     * Cheap check that the bytes really are what the MIME type claims.
     */
    private static function looksLike(OrderFileKind $kind, string $contents): bool
    {
        return match ($kind) {
            OrderFileKind::Pdf => str_starts_with($contents, '%PDF-'),
            OrderFileKind::Image => in_array(@getimagesizefromstring($contents)[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true),
        };
    }
}
