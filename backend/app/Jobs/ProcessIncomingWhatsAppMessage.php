<?php

namespace App\Jobs;

use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Order;
use App\Models\WhatsAppMessage;
use App\Services\Orders\OrderCollector;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Handles one incoming WhatsApp message: files go into the customer's order,
 * anything else gets a short answer.
 */
class ProcessIncomingWhatsAppMessage implements ShouldQueue
{
    use Queueable;

    // Replies and orders must not be duplicated by a retry.
    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $messageId) {}

    public function handle(OrderCollector $collector, WhatsAppClient $whatsApp): void
    {
        $record = WhatsAppMessage::with('business')->find($this->messageId);

        if ($record === null || $record->processed_at !== null) {
            return;
        }

        $message = $record->payload['message'] ?? [];
        $from = (string) ($message['from'] ?? '');
        $business = $record->business;

        // One message per customer at a time, in arrival order.
        Cache::lock("whatsapp-customer:{$business->id}:{$from}", 150)->block(30, function () use ($record, $message, $from, $business, $collector, $whatsApp): void {
            $customer = self::customer($business, $from, $record->payload['contact']['profile']['name'] ?? null);

            $record->update([
                'customer_id' => $customer->id,
                'body' => $message['text']['body'] ?? $message[$message['type'] ?? '']['caption'] ?? $message['document']['filename'] ?? null,
            ]);

            $whatsApp->markAsRead($business, $record->wa_message_id);

            $reply = match ($message['type'] ?? null) {
                'document' => $this->addFile($collector, $business, $customer, $message['document']['id'] ?? '', $message['document']['filename'] ?? null),
                'image' => $this->addFile($collector, $business, $customer, $message['image']['id'] ?? '', null),
                'text', 'interactive', 'button' => Order::openFor($customer) === null ? self::greeting($business) : null,
                default => MediaRejected::unsupported()->getMessage(),
            };

            if ($reply !== null) {
                $whatsApp->sendText($business, $customer, $reply);
            }

            $record->update(['status' => 'processed', 'processed_at' => now()]);
        });
    }

    public function failed(?Throwable $e): void
    {
        WhatsAppMessage::whereKey($this->messageId)->update(['status' => 'failed']);

        logger()->error('WhatsApp: processing an incoming message failed', [
            'message_id' => $this->messageId,
            'error' => $e?->getMessage(),
        ]);
    }

    public static function greeting(Business $business): string
    {
        return "Hola, soy el asistente de {$business->name}. Mándame tus archivos en PDF o tus fotos y te digo cuánto cuesta imprimirlos.";
    }

    /**
     * Add a file to the customer's order. Returns a reply only when it was rejected;
     * accepted files are answered together once they stop arriving.
     */
    private function addFile(OrderCollector $collector, Business $business, Customer $customer, string $mediaId, ?string $filename): ?string
    {
        try {
            $collector->addWhatsAppFile($business, $customer, $mediaId, $filename);

            return null;
        } catch (MediaRejected $e) {
            return $e->getMessage();
        } catch (RequestException $e) {
            logger()->error('WhatsApp: could not download a file', ['business_id' => $business->id, 'error' => $e->getMessage()]);

            return 'No pude descargar tu archivo. ¿Me lo vuelves a mandar?';
        }
    }

    /**
     * The business's customer behind a WhatsApp id. Mexican numbers match by
     * their 10 digits, so a customer who used the web page is the same one.
     */
    private static function customer(Business $business, string $waId, ?string $profileName): Customer
    {
        $phone = Customer::normalizePhone($waId);

        $customer = $phone !== null
            ? $business->customers()->firstOrCreate(['phone' => $phone])
            : $business->customers()->firstOrCreate(['wa_id' => $waId]);

        $customer->wa_id ??= $waId;
        if ($customer->profile_name === null && filled($profileName)) {
            $customer->profile_name = mb_substr(trim($profileName), 0, 60);
        }
        $customer->save();

        return $customer;
    }
}
