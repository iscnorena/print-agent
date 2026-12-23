<?php

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Enums\OrderStep;
use App\Enums\QrSource;
use App\Enums\Sticker;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\Cashier;
use App\Models\Customer;
use App\Models\Order;
use App\Models\QrArrival;
use App\Models\WhatsAppMessage;
use App\Services\Bot\CashConversation;
use App\Services\Bot\GuestDoor;
use App\Services\Bot\ImageSearchConversation;
use App\Services\Bot\LogoConversation;
use App\Services\Bot\OrderConversation;
use App\Services\Bot\PickupQuestion;
use App\Services\Bot\PuzzleConversation;
use App\Services\Bot\RaffleConversation;
use App\Services\Bot\Stickers;
use App\Services\Bot\TopicConversation;
use App\Services\Bot\TranslationConversation;
use App\Services\Orders\OrderCollector;
use App\Services\Payments\TransferReceipts;
use App\Services\Translations\TranslationDesk;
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

    public function handle(OrderCollector $collector, OrderConversation $conversation, WhatsAppClient $whatsApp, ImageSearchConversation $images, TopicConversation $topics, PuzzleConversation $puzzles, RaffleConversation $raffles, PickupQuestion $pickup, CashConversation $cash, TranslationConversation $translations, TranslationDesk $desk, LogoConversation $logos, TransferReceipts $receipts, GuestDoor $door, Stickers $stickers): void
    {
        $record = WhatsAppMessage::with('business')->find($this->messageId);

        if ($record === null || $record->processed_at !== null) {
            return;
        }

        $message = $record->payload['message'] ?? [];
        $from = (string) ($message['from'] ?? '');
        $business = $record->business;

        // One message per customer at a time, in arrival order.
        Cache::lock("whatsapp-customer:{$business->id}:{$from}", 150)->block(30, function () use ($record, $message, $from, $business, $collector, $conversation, $whatsApp, $images, $topics, $puzzles, $raffles, $pickup, $cash, $translations, $desk, $logos, $receipts, $door, $stickers): void {
            $customer = self::customer($business, $from, $record->payload['contact']['profile']['name'] ?? null);

            $record->update([
                'customer_id' => $customer->id,
                'body' => $message['text']['body'] ?? $message[$message['type'] ?? '']['caption'] ?? $message['document']['filename'] ?? null,
            ]);

            $whatsApp->markAsRead($business, $record->wa_message_id);

            // A translation finished while WhatsApp did not let the bot write goes out now.
            $desk->deliverPending($customer);
            $logos->tellPending($customer);

            // A shop's cashier sending the quick sales: texts are for the cash register, not the print bot.
            $cashier = ($message['type'] ?? null) === 'text' ? Cashier::writingTo($business, $from) : null;

            // A bot only for guests: their code lets them in, and then they are greeted like anyone.
            $text = in_array($message['type'] ?? null, ['text', 'interactive', 'button'], true) ? self::input($message) : null;
            if ($cashier === null && $text !== null && $door->open($business, $customer, $from, $text)) {
                $message = ['type' => 'text', 'text' => ['body' => 'Hola']];
            } elseif ($cashier === null && $door->stops($business, $customer, $from, $text)) {
                if ($text !== null) {
                    // Where they saw the printed code counts even if they are not in yet.
                    self::arrival($business, $customer, $record, $text);
                }
                $record->update(['status' => 'processed', 'processed_at' => now()]);

                return;
            }

            $photo = self::photoId($message);
            // The prize of the raffle being made goes on its sheet, not in the order.
            $forRaffle = $photo !== null && $raffles->isWaiting($customer, Order::openFor($customer)?->status === OrderStatus::Quoting);
            // Files sent after asking for a translation are to translate, not to print.
            $toTranslate = ! $forRaffle && in_array($message['type'] ?? null, ['document', 'image'], true) && $translations->isWaiting($customer);
            // The same for a logo to animate.
            $isLogo = ! $forRaffle && ! $toTranslate && in_array($message['type'] ?? null, ['document', 'image'], true) && $logos->isWaiting($customer);
            // The receipt of a transfer for an order that waits for its payment.
            $paying = ! $forRaffle && ! $toTranslate && ! $isLogo ? $receipts->orderFor($customer, $message) : null;
            // Orders go to the shop where the customer picks up: this one, or one its bot serves.
            $shop = $customer->shopFor($business);
            $reply = $cashier !== null ? $cash->answer($cashier, self::input($message)) : ($forRaffle ? $this->takeFile($business, fn () => $raffles->addPhoto($customer, $photo)) : match (true) {
                $toTranslate => $this->takeFile($business, fn () => $translations->addFile($customer, (string) ($message[$message['type']]['id'] ?? ''), $message['document']['filename'] ?? null)),
                $isLogo => $this->takeFile($business, fn () => $logos->addLogo($customer, (string) ($message[$message['type']]['id'] ?? ''), $message['document']['filename'] ?? null)),
                $paying !== null => $this->takeFile($business, fn () => $receipts->keep($business, $paying, (string) ($message[$message['type']]['id'] ?? ''))),
                str_starts_with(self::input($message), TransferReceipts::TO_PRINT) => $this->takeFile($business, fn () => $receipts->toPrint($shop, $customer, self::input($message))),
                default => match ($message['type'] ?? null) {
                    'document' => $this->takeFile($business, fn () => $collector->addWhatsAppFile($shop, $customer, $message['document']['id'] ?? '', $message['document']['filename'] ?? null)),
                    'image' => $this->takeFile($business, fn () => $collector->addWhatsAppFile($shop, $customer, $message['image']['id'] ?? '', null)),
                    'text', 'interactive', 'button' => $this->answer($conversation, $whatsApp, $images, $topics, $puzzles, $raffles, $pickup, $translations, $logos, $business, $customer, self::arrival($business, $customer, $record, self::input($message))),
                    'audio' => self::AUDIO_REPLY,
                    default => self::unavailable($message) ? self::UNAVAILABLE_REPLY : MediaRejected::unsupported()->getMessage(),
                },
            });

            if ($reply !== null) {
                $whatsApp->sendText($business, $customer, $reply);
                if ($reply === self::THANKS_REPLY) {
                    $stickers->send($shop, $customer, Sticker::Hello);
                }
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
     * Someone who comes from a printed QR ("Hola, vi su código en una sopa de letras"):
     * noted for the reports, and from there like anyone who says hello. Without this,
     * "sopa de letras" would read as asking for one. Returns what is left to answer.
     */
    private static function arrival(Business $business, Customer $customer, WhatsAppMessage $record, string $input): string
    {
        $found = QrSource::inMessage($input);
        if ($found === null) {
            return $input;
        }
        [$source, $rest] = $found;

        $isNew = WhatsAppMessage::query()
            ->where('customer_id', $customer->id)
            ->where('direction', 'in')
            ->where('id', '<', $record->id)
            ->doesntExist();
        QrArrival::record($business, $customer, $source, $isNew);

        return $rest !== '' ? $rest : 'Hola';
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
     * Id of the greeting's "Tareas y actividades" button; its options start with "act:".
     */
    public const ACTIVITIES_BUTTON = 'activities';

    /**
     * A reply to the bot's questions goes to the conversation; with no order, a greeting.
     * Wanting something other than printing (merchandise, a special job) gets the
     * shop's person, when it has one.
     */
    private function answer(OrderConversation $conversation, WhatsAppClient $whatsApp, ImageSearchConversation $images, TopicConversation $topics, PuzzleConversation $puzzles, RaffleConversation $raffles, PickupQuestion $pickup, TranslationConversation $translations, LogoConversation $logos, Business $host, Customer $customer, string $input): ?string
    {
        $order = Order::openFor($customer);
        $quoting = $order?->status === OrderStatus::Quoting;

        // A shop's own QR: "Hola, voy a recoger en Papelería Lupita (código de papelería: lupita)".
        if (($found = $host->pickupInMessage($input)) !== null) {
            [$chosen, $rest] = $found;
            $customer->choosePickup($host, $chosen);
            if ($order !== null && $conversation->pickUpAt($order, $chosen)) {
                return null;
            }
            $input = $rest !== '' ? $rest : 'Hola';
        }

        // The answer to "¿En qué papelería vas a recoger?". While an order asks it, the order takes it.
        if (str_starts_with($input, PickupQuestion::PREFIX) && $order?->step !== OrderStep::Pickup) {
            $chosen = PickupQuestion::chosen($host, $input);
            if ($chosen === null) {
                $pickup->ask($host, $customer);

                return null;
            }
            $customer->choosePickup($host, $chosen);
            if ($order !== null) {
                if ($conversation->pickUpAt($order, $chosen)) {
                    return null;
                }

                return 'Listo, recoges en '.$chosen->pickupPlace().'.';
            }
            $input = 'Hola';
        }

        // "Cambiar papelería": the list again, at any point. What it was making is dropped.
        if (self::changesPickup($input) && $host->servesOtherShops()) {
            $images->stopWaiting($customer);
            $puzzles->forget($customer);
            $raffles->forget($customer);
            $translations->forget($customer);
            $logos->forget($customer);
            if ($quoting) {
                $order->update(['last_message_at' => now()]);
                $conversation->changePickup($order);
            } else {
                $pickup->ask($host, $customer);
            }

            return null;
        }

        // A new customer of a bot that serves other shops says first where they pick up.
        if ($order === null && ! self::asksForHours($input) && $customer->needsPickupChoice($host)) {
            $pickup->ask($host, $customer, "Hola, soy {$host->botIntroduction()}. Antes de empezar, ¿en qué papelería vas a recoger tus impresiones?");

            return null;
        }

        $business = $customer->shopFor($host);
        $options = self::modules($business, $customer, $images);
        $activities = array_intersect_key($options, Business::ACTIVITIES);

        // "¿A qué hora cierran?": answered at any point, the pending question stays as it was.
        if (self::asksForHours($input)) {
            return self::hoursReply($business);
        }

        // "Tareas y actividades": the list of what the shop offers, and each option.
        if ($input === self::ACTIVITIES_BUTTON) {
            $whatsApp->sendList($business, $customer, '¿Qué necesitas?', 'Ver actividades', array_combine(
                array_map(fn (string $key): string => "act:{$key}", array_keys($options)),
                $options,
            ), array_fill_keys(
                array_map(fn (string $key): string => "act:{$key}", array_filter(array_keys($options), $business->isTesting(...))),
                '(prueba)',
            ));

            return null;
        }
        if (str_starts_with($input, 'act:')) {
            $activity = substr($input, 4);
            if (! isset($options[$activity])) {
                return 'Esa opción ya no está disponible. Si quieres imprimir, mándame tus archivos o tus fotos.';
            }
            $raffles->forget($customer);
            $translations->forget($customer);
            $logos->forget($customer);
            if ($activity === LogoConversation::ACTIVITY) {
                $images->stopWaiting($customer);
                $puzzles->forget($customer);
                $logos->start($business, $customer);

                return null;
            }
            if ($activity === TranslationConversation::ACTIVITY) {
                $images->stopWaiting($customer);
                $puzzles->forget($customer);
                $translations->start($business, $customer);

                return null;
            }
            if ($activity === Business::ACTIVITY_RAFFLE) {
                $images->stopWaiting($customer);
                $puzzles->forget($customer);
                $raffles->start($business, $customer, overOrder: $quoting);

                return null;
            }
            if ($activity === Business::ACTIVITY_TOPICS) {
                $images->stopWaiting($customer);

                return 'Escribe «monografía de» y el tema. Por ejemplo: monografía de Benito Juárez, o biografía de Leona Vicario.';
            }
            if ($activity === Business::ACTIVITY_IMAGES) {
                $input = ImageSearchConversation::BUTTON;
            } else {
                $images->stopWaiting($customer);
                $puzzles->start($business, $customer, $activity);

                return null;
            }
        }

        // "Animar mi logo", and the answers about it. "Quiero imprimir" leaves it.
        if ($input === self::PRINT_BUTTON || self::wantsToPrint($input)) {
            TransferReceipts::customerPrints($customer);
            $logos->forget($customer);
        } elseif ($logos->handle($business, $customer, $input, $quoting)) {
            $images->stopWaiting($customer);
            $puzzles->forget($customer);
            $raffles->forget($customer);
            $translations->forget($customer);

            return null;
        }

        // "¿Me lo traducen?", and the answers about a translation. "Quiero imprimir" leaves it.
        if ($input === self::PRINT_BUTTON) {
            $translations->forget($customer);
        } elseif ($translations->handle($business, $customer, $input)) {
            $images->stopWaiting($customer);
            $puzzles->forget($customer);
            $raffles->forget($customer);

            return null;
        }

        // "Lista de rifa", and the answers to its questions.
        if ($raffles->handle($business, $customer, $input, $quoting)) {
            $images->stopWaiting($customer);
            $puzzles->forget($customer);

            return null;
        }

        // "Sopa de letras de animales", "crucigrama", and the answers to their questions.
        if ($input !== ImageSearchConversation::BUTTON && $puzzles->handle($business, $customer, $input, $quoting)) {
            $images->stopWaiting($customer);

            return null;
        }

        // "Monografía de Benito Juárez": a sheet with Wikipedia's text and picture joins the order.
        if (! $quoting && isset($activities[Business::ACTIVITY_TOPICS]) && ($topic = TopicConversation::asksForTopic($input)) !== null) {
            $images->stopWaiting($customer);
            $topics->make($business, $customer, $topic);

            return null;
        }

        // "Buscar imagen": its button, its list, or asking for an image of something.
        if (isset($activities[Business::ACTIVITY_IMAGES]) && $images->handle($business, $customer, $input, $quoting)) {
            return null;
        }

        if ($order === null && ($input === self::PRINT_BUTTON || self::wantsToPrint($input))) {
            return ($business->showsPrices() ? self::PRINT_REPLY : self::PRINT_REPLY_NO_PRICE).self::closedNote($business);
        }

        // Paperwork, merchandise or editing go to a person, also in the middle of an order;
        // a plain "quiero hablar con alguien" only when the shop has someone to write to.
        $topic = $input === self::HUMAN_BUTTON ? self::TOPIC_PERSON : self::personTopic($input, $order !== null);
        if ($topic !== null && ($topic !== self::TOPIC_PERSON || $business->humanChatLink() !== null)) {
            return self::handoff($business, $topic, $order !== null);
        }

        // "Gracias" after the folio: a short reply, not the whole greeting again.
        // While the bot is still asking about an order, the conversation answers it.
        if (self::isThanks($input) && ! in_array($order?->status, [OrderStatus::Quoting, OrderStatus::Abandoned], true)) {
            return self::THANKS_REPLY;
        }

        if ($order === null) {
            $buttons = [self::PRINT_BUTTON => 'Quiero imprimir'];
            $text = self::greeting($business);
            if (! $business->isOpen() && ($opens = $business->nextOpeningText()) !== null) {
                $text .= " Ahorita estamos cerrados; abrimos {$opens}, pero puedes mandarme tus archivos y te los tenemos listos.";
            }
            if ($options !== []) {
                $buttons[self::ACTIVITIES_BUTTON] = 'Tareas y actividades';
                $homework = array_intersect_key(self::GREETING_NAMES, $activities);
                $text .= $homework !== [] ? ' También te ayudo con tus tareas: '.self::listing($homework).'.' : '';
                $text .= isset($activities[Business::ACTIVITY_RAFFLE]) ? ' Si vas a hacer una rifa, te armo la lista.' : '';
                $text .= isset($options[TranslationConversation::ACTIVITY]) ? ' También traduzco documentos del inglés al español.' : '';
                $text .= isset($options[LogoConversation::ACTIVITY]) ? ' Y animo tu logo.' : '';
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

    /** How the greeting names each extra for homework. */
    private const GREETING_NAMES = [
        Business::ACTIVITY_IMAGES => 'imágenes',
        Business::ACTIVITY_TOPICS => 'monografías',
        Business::ACTIVITY_WORD_SEARCH => 'sopas de letras',
        Business::ACTIVITY_CROSSWORD => 'crucigramas',
    ];

    /**
     * The extras this customer gets at this shop, as [key => name]. Image search also needs the image bank.
     *
     * @return array<string, string>
     */
    public static function modules(Business $business, Customer $customer, ImageSearchConversation $images): array
    {
        return array_filter(
            Business::MODULES,
            fn (string $key): bool => $business->offersTo($key, $customer) && ($key !== Business::ACTIVITY_IMAGES || $images->available()),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * "a, b y c".
     *
     * @param  array<array-key, string>  $items
     */
    private static function listing(array $items): string
    {
        $items = array_values($items);

        return count($items) > 1 ? implode(', ', array_slice($items, 0, -1)).' y '.end($items) : (string) ($items[0] ?? '');
    }

    public const UNAVAILABLE_REPLY = 'No alcancé a ver tu mensaje. ¿Me lo vuelves a mandar? Si quieres imprimir, mándame tus archivos o tus fotos.';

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
        // An "Apoyo" shop's customers never hear the host's name; a "Paquete" shop's hear its own.
        if (! $business->showsPrices()) {
            $who = $business->isSupport() ? 'tu asistente para imprimir' : $business->botIntroduction();

            return "Hola, soy {$who}. Mándame tus archivos o tus fotos y te los dejo listos para recoger en {$business->pickupPlace()}.";
        }

        return "Hola, soy {$business->botIntroduction()}. Mándame tus archivos o tus fotos y te digo cuánto cuesta imprimirlos.";
    }

    public const PRINT_REPLY = 'Va. Mándame tus archivos o tus fotos; puedes mandar varios seguidos. Cuando terminen de llegar te digo cuánto cuesta.';

    public const PRINT_REPLY_NO_PRICE = 'Va. Mándame tus archivos o tus fotos; puedes mandar varios seguidos. Cuando terminen de llegar te mando cómo quedan.';

    /**
     * Words of someone who wants to print: the bot's job, so it asks for the files.
     */
    public static function wantsToPrint(string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()->squish()->toString();

        return preg_match('/\b(imprimir|imprimen|imprimes|imprime|impresion|impresiones|copias?)\b/', $text) === 1;
    }

    public const THANKS_REPLY = '¡De nada! Aquí estamos para lo que necesites.';

    /**
     * A message that only thanks ("gracias", "muchas gracias, bye", "👍"),
     * without asking for anything else.
     */
    public static function isThanks(string $input): bool
    {
        if (preg_match('/^[\x{1F44D}\x{1F64F}\x{1F64C}\x{1F60A}\x{2764}\x{FE0F}\x{1F3FB}-\x{1F3FF}\s!.]+$/u', trim($input)) === 1) {
            return true;
        }
        $text = Str::of($input)->lower()->ascii()->replaceMatches('/[^a-z ]/', ' ')->squish()->toString();

        return preg_match('/^((ok|okay|va|vale|si|sale|perfecto|listo|excelente|muy bien|bueno)\s)*(muchas |mil |muchisimas )?(gracias|grax|grs|gracias? (joven|senorita|amiga?o?)|te lo agradezco|se lo agradezco|thanks|thank you)( (muchas gracias|bye|hasta luego|saludos|que tenga buen dia|igualmente|ok))*$/', $text) === 1;
    }

    public const AUDIO_REPLY = 'No puedo escuchar audios. ¿Me lo escribes? Si es para imprimir, mándame tus archivos o fotos.';

    public const TOPIC_PAPERWORK = 'paperwork';

    public const TOPIC_PRODUCTS = 'products';

    public const TOPIC_EDITING = 'editing';

    public const TOPIC_PERSON = 'person';

    /**
     * What a person at the shop has to see, or null when it is the bot's:
     * paperwork (actas, CURP, SAT, CFE), buying merchandise, editing an image,
     * or plainly asking for someone. With an order going, only the first three,
     * so "¿tienen opalina?" does not interrupt the quote.
     */
    public static function personTopic(string $input, bool $hasOrder = false): ?string
    {
        $text = Str::of($input)->lower()->ascii()->squish()->toString();

        return match (true) {
            preg_match('/\b(tramites?|tramitar|gestoria|constancias?|situacion fiscal|rfc|sat|cfe|recibos? de (la )?luz)\b/', $text) === 1,
            preg_match('/\b(actas?|curp)\b/', $text) === 1 && ! self::wantsToPrint($input) => self::TOPIC_PAPERWORK,
            preg_match('/\b(foami|fomi|foamy|cartulinas?|fieltro|liston(es)?|silicon|silicona|marcador(es)?|plumones|resistol|pegamento|utiles|papel crepe|papel china|velcro|rafia|cuadernos?|libretas?|pliegos?|engargolad[oa]s?|engargolar|engargolan|enmicar|enmicad[oa]s?|enmican|enmicas)\b/', $text) === 1,
            ! $hasOrder && preg_match('/\b(venden|vendes|venta|ventas|tienen|tienes|comprar|compro|mercancia|productos?|articulos?)\b/', $text) === 1 => self::TOPIC_PRODUCTS,
            preg_match('/\b(editar|editen|edites|edicion|retocar|photoshop|disenar|disenen|disenes|(hacer|haga|hagan|hagas) un diseno|(poner|ponerle|pongan|pongas|ponle) (un |el )?(fondo|nombre)|quit(a|ale|ar|arle|en|enle) (el )?fondo)\b/', $text) === 1 => self::TOPIC_EDITING,
            ! $hasOrder && preg_match('/\b(asesor|asesora|persona|humano|encargad[oa]|hablar con|atiendan|atender|informes|pedido especial)\b/', $text) === 1 => self::TOPIC_PERSON,
            default => null,
        };
    }

    public static function handoff(Business $business, string $topic = self::TOPIC_PERSON, bool $hasOrder = false): string
    {
        $what = match ($topic) {
            self::TOPIC_PAPERWORK => 'trámites como actas, CURP o constancias',
            self::TOPIC_PRODUCTS => 'comprar productos de la papelería',
            self::TOPIC_EDITING => 'diseñar o editar imágenes',
            default => 'eso',
        };
        $link = $business->humanChatLink();
        $reply = $link !== null
            ? "Para {$what} te atiende una persona de {$business->name}. Escríbele aquí: {$link}"
            : "Para {$what} te atendemos en {$business->name}; con gusto lo vemos ahí.";

        return $reply."\n\n".($hasOrder ? 'Tu pedido de impresión sigue aquí.' : 'Si también quieres imprimir, mándame tus archivos por aquí.');
    }

    /**
     * "Cambiar papelería", "quiero cambiar de papelería", "otra papelería": the whole message, so a
     * file's name or a question that mentions a shop is not taken for it.
     */
    public static function changesPickup(string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()->replaceMatches('/[^a-z ]+/', ' ')->squish()->toString();

        return preg_match('/^((quiero|quisiera|necesito|puedo|me gustaria) )?(cambiar|cambio)( de| la| mi)? (papeleria|sucursal)( por favor)?$|^((quiero )?(recoger )?en )?otra (papeleria|sucursal)$/', $text) === 1;
    }

    /**
     * "¿A qué hora abren?", "¿ya está abierto?", "¿cuál es su horario?".
     */
    public static function asksForHours(string $input): bool
    {
        $text = Str::of($input)->lower()->ascii()->squish()->toString();

        return preg_match('/\b(a que hora|horarios?|abren|abrieron|abriran|cierran|cerraron|cerraran|abiert[oa]s?|cerrad[oa]s?)\b/', $text) === 1;
    }

    public static function hoursReply(Business $business): string
    {
        $hours = ucfirst($business->hoursText());
        $opens = $business->nextOpeningText();

        return match (true) {
            $business->isOpen() => 'Sí, estamos abiertos; '.$business->closingTodayText().".\n\nNuestro horario: {$hours}.",
            $opens !== null => "Ahorita estamos cerrados; abrimos {$opens}. Puedes mandarme tus archivos y te los tenemos listos.\n\nNuestro horario: {$hours}.",
            default => "Nuestro horario: {$hours}.",
        };
    }

    /**
     * " Ahorita estamos cerrados; abrimos mañana a las 9 am." Empty while open.
     */
    public static function closedNote(Business $business): string
    {
        $opens = $business->isOpen() ? null : $business->nextOpeningText();

        return $opens === null ? '' : " Ahorita estamos cerrados; abrimos {$opens} y te lo tenemos listo.";
    }

    /**
     * The media id of a photo, also one sent as a document. Null when it is another thing.
     *
     * @param  array<string, mixed>  $message
     */
    private static function photoId(array $message): ?string
    {
        $type = $message['type'] ?? null;
        $isPhoto = $type === 'image' || ($type === 'document' && str_starts_with((string) ($message['document']['mime_type'] ?? ''), 'image/'));

        return $isPhoto ? (string) ($message[$type]['id'] ?? '') : null;
    }

    /**
     * Take a file the customer sent. Returns a reply only when it was rejected;
     * accepted files are answered together once they stop arriving.
     *
     * @param  callable(): mixed  $take
     */
    private function takeFile(Business $business, callable $take): ?string
    {
        try {
            $take();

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
