<?php

namespace App\Services\Bot;

use App\Enums\LogoOrderStatus;
use App\Enums\TranslationStatus;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Guest;
use App\Models\LogoOrder;
use App\Models\Order;
use App\Models\Translation;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A bot only for guests asks for the code the counter gave them. The code works once, from the
 * phone it was given to; from then on that phone is in.
 */
class GuestDoor
{
    private const TRIES = 5;

    private const WAIT_SECONDS = 3600;

    /** Several files in a row get one answer. */
    private const REPEAT_SECONDS = 60;

    public const ASK = "Hola 👋 Este asistente es solo para invitados.\n\nEscribe tu código para entrar. ¿No tienes? Pídelo en el mostrador de la papelería al hacer tu compra.";

    public const WRONG = 'Ese código no es de este número. Revísalo y escríbelo otra vez, tal como te lo dieron en la papelería.';

    public const EXPIRED = 'Tu código ya venció. Pide otro en el mostrador de la papelería; te lo dan al momento.';

    public const WAIT = 'Fueron muchos intentos. Espera una hora y vuelve a escribir tu código, o pide otro en el mostrador de la papelería.';

    public function __construct(private WhatsAppClient $whatsApp) {}

    /**
     * Their code opens the bot and says where they pick up. It also works while the bot is open to everybody.
     */
    public function open(Business $bot, Customer $customer, string $waId, string $text): bool
    {
        if (! Guest::looksLikeCode($text) || RateLimiter::tooManyAttempts(self::key($bot, $customer), self::TRIES)) {
            return false;
        }
        $guest = Guest::writingTo($bot, $waId)->get()->first(fn (Guest $guest): bool => $guest->isCode($text) && ! $guest->codeExpired());
        if ($guest === null) {
            return false;
        }

        RateLimiter::clear(self::key($bot, $customer));
        if ($guest->activated_at === null) {
            $guest->update(['activated_at' => now()]);
            if ($guest->business->isHosted() || $bot->servesOtherShops()) {
                $customer->choosePickup($bot, $guest->business);
            }
            // An "Apoyo" shop's customers hear its own name, never the host's.
            $this->whatsApp->sendText($guest->business, $customer, "🔓 *¡Acceso desbloqueado, {$guest->name}!*\n\nYa estás en la lista de invitados de *{$guest->business->name}*. Este asistente es todo tuyo.");
        }

        return true;
    }

    /**
     * Whether this customer stays outside, already told why.
     */
    public function stops(Business $bot, Customer $customer, string $waId, ?string $text): bool
    {
        if (! $bot->guests_only || Guest::writingTo($bot, $waId)->whereNotNull('activated_at')->exists() || self::hasSomethingGoing($customer)) {
            return false;
        }

        $reply = $this->answer($bot, $customer, $waId, $text);
        if ($text !== null || Cache::add("guest-asked:{$bot->id}:{$customer->id}", true, self::REPEAT_SECONDS)) {
            $this->whatsApp->sendText($bot, $customer, $reply);
        }

        return true;
    }

    private function answer(Business $bot, Customer $customer, string $waId, ?string $text): string
    {
        if ($text === null || $bot->pickupInMessage($text) !== null || ! Guest::looksLikeCode($text)) {
            return filled($bot->bot_name) ? str_replace('Este asistente es', "Soy {$bot->bot_name}, un asistente", self::ASK) : self::ASK;
        }
        if (RateLimiter::tooManyAttempts(self::key($bot, $customer), self::TRIES)) {
            return self::WAIT;
        }
        if (Guest::writingTo($bot, $waId)->get()->contains(fn (Guest $guest): bool => $guest->isCode($text))) {
            return self::EXPIRED;
        }
        RateLimiter::hit(self::key($bot, $customer), self::WAIT_SECONDS);

        return RateLimiter::tooManyAttempts(self::key($bot, $customer), self::TRIES) ? self::WAIT : self::WRONG;
    }

    /**
     * What they ordered before the bot closed is finished, code or not.
     */
    private static function hasSomethingGoing(Customer $customer): bool
    {
        return Order::openFor($customer) !== null
            || Translation::query()->where('customer_id', $customer->id)->whereNotIn('status', [TranslationStatus::Delivered, TranslationStatus::Cancelled])->exists()
            || LogoOrder::query()->where('customer_id', $customer->id)->whereNotIn('status', [LogoOrderStatus::Delivered, LogoOrderStatus::Cancelled])->exists();
    }

    private static function key(Business $bot, Customer $customer): string
    {
        return "guest-code:{$bot->id}:{$customer->id}";
    }
}
