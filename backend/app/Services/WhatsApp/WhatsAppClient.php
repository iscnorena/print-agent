<?php

namespace App\Services\WhatsApp;

use App\Models\Business;
use App\Models\Customer;
use App\Models\WhatsAppMessage;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp Cloud API calls. Messages go out from the business's own number;
 * the token is the platform's (one Meta system user for every number).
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
            WhatsAppMessage::create([
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'wa_message_id' => $messageId,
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
            ->baseUrl($this->graphUrl($business->whatsapp_phone_number_id))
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
