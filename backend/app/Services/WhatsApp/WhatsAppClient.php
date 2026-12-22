<?php

namespace App\Services\WhatsApp;

use App\Models\Business;
use App\Models\Customer;
use App\Models\WhatsAppMessage;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * WhatsApp Cloud API calls. Messages go out from the business's own number, or
 * from its host's for a shop served by another shop's bot; the token is the
 * platform's (one Meta system user for every number).
 */
class WhatsAppClient
{
    /**
     * Send a text message. Returns Meta's message id, or null when it failed (logged).
     */
    public function sendText(Business $business, Customer $customer, string $body): ?string
    {
        return $this->send($business, $customer, 'text', ['text' => ['body' => $body]], $body);
    }

    /**
     * Up to 3 reply buttons (titles up to 20 characters), optionally under an image.
     *
     * @param  array<string, string>  $buttons  [id => title]
     */
    public function sendButtons(Business $business, Customer $customer, string $body, array $buttons, ?string $headerImageId = null, ?string $footer = null): ?string
    {
        $interactive = array_filter([
            'type' => 'button',
            'header' => $headerImageId !== null ? ['type' => 'image', 'image' => ['id' => $headerImageId]] : null,
            'body' => ['text' => Str::limit($body, 1024, '')],
            'footer' => $footer !== null ? ['text' => Str::limit($footer, 60, '')] : null,
            'action' => [
                'buttons' => collect($buttons)->take(3)->map(fn (string $title, string|int $id): array => [
                    'type' => 'reply',
                    'reply' => ['id' => (string) $id, 'title' => Str::limit($title, 20, '')],
                ])->values()->all(),
            ],
        ]);

        return $this->send($business, $customer, 'interactive', ['interactive' => $interactive], $body);
    }

    /**
     * An image already uploaded with uploadMedia(), with a short caption.
     */
    public function sendImage(Business $business, Customer $customer, string $mediaId, string $caption): ?string
    {
        return $this->send($business, $customer, 'image', ['image' => ['id' => $mediaId, 'caption' => Str::limit($caption, 1024, '')]], $caption);
    }

    /**
     * A sticker (WebP, 512 x 512) already uploaded with uploadMedia(). Its name is only for our record.
     */
    public function sendSticker(Business $business, Customer $customer, string $mediaId, string $name): ?string
    {
        return $this->send($business, $customer, 'sticker', ['sticker' => ['id' => $mediaId]], $name);
    }

    /**
     * An MP4 already uploaded with uploadMedia(), with a short caption.
     */
    public function sendVideo(Business $business, Customer $customer, string $mediaId, string $caption): ?string
    {
        return $this->send($business, $customer, 'video', ['video' => ['id' => $mediaId, 'caption' => Str::limit($caption, 1024, '')]], $caption);
    }

    /**
     * A file already uploaded with uploadMedia().
     */
    public function sendDocument(Business $business, Customer $customer, string $mediaId, string $filename): ?string
    {
        return $this->send($business, $customer, 'document', ['document' => ['id' => $mediaId, 'filename' => $filename]], $filename);
    }

    /**
     * A list of up to 10 options (titles up to 24 characters) behind a button.
     *
     * @param  array<string, string>  $rows  [id => title]
     */
    public function sendList(Business $business, Customer $customer, string $body, string $button, array $rows, array $descriptions = []): ?string
    {
        return $this->send($business, $customer, 'interactive', ['interactive' => [
            'type' => 'list',
            'body' => ['text' => Str::limit($body, 1024, '')],
            'action' => [
                'button' => Str::limit($button, 20, ''),
                'sections' => [[
                    'title' => Str::limit($button, 24, ''),
                    'rows' => collect($rows)->take(10)->map(fn (string $title, string|int $id): array => array_filter([
                        'id' => (string) $id,
                        'title' => Str::limit($title, 24, ''),
                        'description' => Str::limit($descriptions[$id] ?? '', 72, ''),
                    ], fn (string $text): bool => $text !== ''))->values()->all(),
                ]],
            ],
        ]], $body);
    }

    /**
     * Upload a file (e.g. a preview image) and return its media id, without keeping it on disk.
     *
     * @throws RequestException
     */
    public function uploadMedia(Business $business, string $contents, string $filename, string $mime): string
    {
        return (string) $this->numberRequest($business)
            ->attach('file', $contents, $filename, ['Content-Type' => $mime])
            ->post('media', ['messaging_product' => 'whatsapp', 'type' => $mime])
            ->throw()
            ->json('id');
    }

    /**
     * WhatsApp lets a business write freely only within 24 hours of the customer's last message.
     */
    public function withinServiceWindow(Business $business, Customer $customer): bool
    {
        return WhatsAppMessage::query()
            ->where('business_id', $business->sender()->id)
            ->where('customer_id', $customer->id)
            ->where('direction', 'in')
            ->where('created_at', '>=', now()->subHours(24)->addMinutes(5))
            ->exists();
    }

    /**
     * Blue ticks plus the "typing…" indicator while the bot works.
     */
    public function markAsRead(Business $business, string $messageId): void
    {
        $this->numberRequest($business)->post('messages', [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
            'typing_indicator' => ['type' => 'text'],
        ]);
    }

    /**
     * Where and how big a received file is. Meta's URL expires in minutes.
     *
     * @return array{url: string, mime: string, size: int}
     *
     * @throws RequestException
     */
    public function mediaInfo(string $mediaId): array
    {
        $response = $this->request()->get($this->graphUrl($mediaId))->throw();

        return [
            'url' => (string) $response->json('url'),
            'mime' => (string) $response->json('mime_type'),
            'size' => (int) $response->json('file_size'),
        ];
    }

    /**
     * Download a received file to memory (the URL from mediaInfo).
     *
     * @throws RequestException
     */
    public function download(string $url): string
    {
        return $this->request()->timeout(60)->get($url)->throw()->body();
    }

    /**
     * WhatsApp id to reply to. Mexican mobiles arrive as 521XXXXXXXXXX but
     * the Cloud API expects 52XXXXXXXXXX when sending.
     */
    public static function recipient(Customer $customer): string
    {
        if ($customer->phone !== null) {
            return '52'.$customer->phone;
        }

        return preg_replace('/\D/', '', (string) $customer->wa_id);
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function send(Business $business, Customer $customer, string $type, array $content, ?string $logBody): ?string
    {
        $business = $business->sender();
        $response = $this->numberRequest($business)->post('messages', [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => self::recipient($customer),
            'type' => $type,
            ...$content,
        ]);

        if ($response->failed()) {
            logger()->error('WhatsApp: sending failed', [
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'type' => $type,
                'status' => $response->status(),
                'error' => $response->json('error.message'),
            ]);

            return null;
        }

        $messageId = $response->json('messages.0.id');
        if ($messageId !== null) {
            // The message is already sent: keeping a record must never break the conversation.
            WhatsAppMessage::firstOrCreate(['wa_message_id' => $messageId], [
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'direction' => 'out',
                'type' => $type,
                'body' => $logBody,
                'status' => 'sent',
            ]);
        }

        return $messageId;
    }

    /**
     * Requests on behalf of the business's number (/{phone_number_id}/...).
     */
    private function numberRequest(Business $business): PendingRequest
    {
        return $this->request()
            ->baseUrl($this->graphUrl((string) $business->sender()->whatsapp_phone_number_id))
            ->retry(2, 500, throw: false);
    }

    private function request(): PendingRequest
    {
        return Http::withToken((string) config('whatsapp.token'))
            ->acceptJson()
            ->timeout(15);
    }

    private function graphUrl(string $path): string
    {
        return rtrim((string) config('whatsapp.base_url'), '/').'/'.config('whatsapp.api_version').'/'.$path;
    }
}
