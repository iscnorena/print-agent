<?php

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Order;
use App\Models\WhatsAppMessage;
use App\Services\Bot\ImageSearchConversation;
use App\Services\Bot\OrderConversation;
use App\Services\Orders\OrderCollector;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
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

    public function handle(OrderCollector $collector, OrderConversation $conversation, WhatsAppClient $whatsApp, ImageSearchConversation $images): void
    {
        $record = WhatsAppMessage::with('business')->find($this->messageId);

        if ($record === null || $record->processed_at !== null) {
            return;
        }

        $message = $record->payload['message'] ?? [];
        $from = (string) ($message['from'] ?? '');
        $business = $record->business;

        // One message per customer at a time, in arrival order.
        Cache::lock("whatsapp-customer:{$business->id}:{$from}", 150)->block(30, function () use ($record, $message, $from, $business, $collector, $conversation, $whatsApp, $images): void {
            $customer = self::customer($business, $from, $record->payload['contact']['profile']['name'] ?? null);

            $record->update([
                'customer_id' => $customer->id,
                'body' => $message['text']['body'] ?? $message[$message['type'] ?? '']['caption'] ?? $message['document']['filename'] ?? null,
            ]);

            $whatsApp->markAsRead($business, $record->wa_message_id);

            $reply = match ($message['type'] ?? null) {
                'document' => $this->addFile($collector, $business, $customer, $message['document']['id'] ?? '', $message['document']['filename'] ?? null),
                'image' => $this->addFile($collector, $business, $customer, $message['image']['id'] ?? '', null),
                'text', 'interactive', 'button' => $this->answer($conversation, $whatsApp, $images, $business, $customer, self::input($message)),
                default => self::unavailable($message) ? self::UNAVAILABLE_REPLY : MediaRejected::unsupported()->getMessage(),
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

    /**
     * What the customer typed, or the id of the button or list option they chose.
     *
     * @param  array<string, mixed>  $message
     */
    public static function input(array $message): string
    {
        return (string) ($message['interactive']['button_reply']['id']
            ?? $message['interactive']['list_reply']['id']
            ?? $message['button']['payload']
            ?? $message['text']['body']
            ?? '');
    }

    /**
     * Id of the greeting's "talk to a person" button.
     */
    public const HUMAN_BUTTON = 'human';

    /**
     * Id of the greeting's "I want to print" button.
     */
    public const PRINT_BUTTON = 'print';

    /**
     * A reply to the bot's questions goes to the conversation; with no order, a greeting.
     * Wanting something other than printing (merchandise, a special job) gets the
     * shop's person, when it has one.
     */
    private function answer(OrderConversation $conversation, WhatsAppClient $whatsApp, ImageSearchConversation $images, Business $business, Customer $customer, string $input): ?string
    {
        $order = Order::openFor($customer);

        // "Buscar imagen": its button, its list, or asking for an image of something.
        if ($images->available() && $images->handle($business, $customer, $input, $order?->status === OrderStatus::Quoting)) {
            return null;
        }

        if ($order === null && ($input === self::PRINT_BUTTON || self::wantsToPrint($input))) {
            return self::PRINT_REPLY;
        }

        if ($business->humanChatLink() !== null && ($input === self::HUMAN_BUTTON || ($order === null && self::wantsAPerson($input)))) {
            return self::handoff($business);
        }

        if ($order === null) {
            $buttons = [self::PRINT_BUTTON => 'Quiero imprimir'];
            $text = self::greeting($business);
            if ($images->available()) {
                $buttons[ImageSearchConversation::BUTTON] = 'Buscar imagen';
                $text .= ' También te busco imágenes para tus tareas.';
            }
            if ($business->humanChatLink() !== null) {
                $buttons[self::HUMAN_BUTTON] = 'Hablar con alguien';
                $text .= ' Si buscas otra cosa, como comprar algo de la papelería, toca Hablar con alguien.';
            }

            $whatsApp->sendButtons($business, $customer, $text, $buttons);

            return null;
        }

        // Every message reopens WhatsApp's 24-hour window: the follow-up counts from here.
        $order->update(['last_message_at' => now()]);
        $order->load(['files', 'business', 'customer', 'location']);

        // The customer went quiet and is back before the files were deleted: pick it up.
        if ($order->status === OrderStatus::Abandoned && ! OrderConversation::wantsToCancel($input)) {
            $conversation->resume($order, $input);

            return null;
        }

        if (in_array($order->status, [OrderStatus::Quoting, OrderStatus::Abandoned], true) || OrderConversation::wantsToCancel($input)) {
            $conversation->handle($order, $input);

            return null;
        }

        // Files are still arriving: the bot answers once they stop.
        return null;
    }

    public const UNAVAILABLE_REPLY = 'No alcancé a ver tu mensaje. ¿Me lo vuelves a mandar? Si quieres imprimir, mándame tus archivos en PDF o tus fotos.';

    /**
     * Meta could not hand over the message's content ("This message is
     * unavailable", 131060), as happens with the first message of a new chat.
     * It is not something the customer chose to send, so ask for it again.
     *
     * @param  array<string, mixed>  $message
     */
    public static function unavailable(array $message): bool
    {
        return collect($message['errors'] ?? [])->contains(fn ($error): bool => (int) ($error['code'] ?? 0) === 131060);
    }

    public static function greeting(Business $business): string
    {
        return "Hola, soy el asistente de {$business->name}. Mándame tus archivos en PDF o tus fotos y te digo cuánto cuesta imprimirlos.";
    }

    public const PRINT_REPLY = 'Va. Mándame tus archivos en PDF o tus fotos; puedes mandar varios seguidos. Cuando terminen de llegar te digo cuánto cuesta.';

    /**
     * Words of someone who wants to print: the bot's job, so it asks for the files.
     */
    public static function wantsToPrint(string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()->squish()->toString();

        return preg_match('/\b(imprimir|imprimen|imprimes|imprime|impresion|impresiones|copias?)\b/', $text) === 1;
    }

    /**
     * Words of someone after something the bot does not do: buying merchandise,
     * asking what the shop sells, or asking for a person.
     */
    public static function wantsAPerson(string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()->squish()->toString();

        return preg_match('/\b(venden|vendes|venta|ventas|tienen|tienes|comprar|compro|mercancia|productos?|articulos?|asesor|asesora|persona|humano|encargad[oa]|hablar con|atiendan|atender|informes|pedido especial)\b/', $text) === 1;
    }

    public static function handoff(Business $business): string
    {
        return "Para eso te atiende una persona de {$business->name}. Escríbele aquí: {$business->humanChatLink()}\n\nSi también quieres imprimir, mándame tus archivos por aquí.";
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
