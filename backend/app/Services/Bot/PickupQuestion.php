<?php

namespace App\Services\Bot;

use App\Models\Business;
use App\Models\Customer;
use App\Services\WhatsApp\WhatsAppClient;

/**
 * "¿En qué papelería vas a recoger?": for a bot that serves other shops. The
 * answer says where the customer's orders go, and whether they get a price.
 */
class PickupQuestion
{
    /** Ids of its options: "pickup:12", plus "pickup:keep" and "pickup:other" to confirm the last one. */
    public const PREFIX = 'pickup:';

    public const KEEP = 'pickup:keep';

    public const OTHER = 'pickup:other';

    public function __construct(private WhatsAppClient $whatsApp) {}

    /**
     * The list of shops, with their addresses in the message.
     */
    public function ask(Business $host, Customer $customer, string $intro = '¿En qué papelería vas a recoger?'): void
    {
        $choices = $host->pickupChoices();
        $places = $choices->map(fn (Business $shop): string => '• '.$shop->name.(filled($shop->address) ? ": {$shop->address}" : ''))->implode("\n");

        $this->whatsApp->sendList($host, $customer, "{$intro}\n\n{$places}", 'Elegir papelería', $choices
            ->mapWithKeys(fn (Business $shop): array => [self::PREFIX.$shop->id => $shop->name])
            ->all());
    }

    /**
     * A customer who picked up at a shop before: the same one, or another?
     */
    public function confirm(Business $shop, Customer $customer): void
    {
        $this->whatsApp->sendButtons($shop, $customer, '¿Lo recoges en '.$shop->pickupPlace().'?', [
            self::KEEP => 'Sí, ahí',
            self::OTHER => 'Otra papelería',
        ]);
    }

    /**
     * The shop chosen in the list, or null when the answer is not one of them.
     */
    public static function chosen(Business $host, string $input): ?Business
    {
        if (preg_match('/^pickup:(\d+)$/', trim($input), $match) !== 1) {
            return null;
        }

        return $host->pickupChoices()->firstWhere('id', (int) $match[1]);
    }
}
