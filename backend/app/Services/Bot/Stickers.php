<?php

namespace App\Services\Bot;

use App\Enums\Sticker;
use App\Models\Business;
use App\Models\Customer;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The stickers a shop's bot sends after some messages. They are decoration: the text
 * goes first, and a sticker that fails never breaks what the bot was doing.
 */
class Stickers
{
    /** The sets a shop can choose, by folder in resources/stickers. */
    public const SETS = ['gabbana' => 'Perrita Gabbana'];

    /** Meta keeps an uploaded file 30 days. */
    private const KEEP_DAYS = 25;

    public function __construct(private WhatsAppClient $whatsApp) {}

    public function send(Business $business, Customer $customer, Sticker $sticker): void
    {
        $set = $business->sticker_set;
        if ($set === null || ! isset(self::SETS[$set])) {
            return;
        }

        try {
            $contents = file_get_contents(resource_path("stickers/{$set}/{$sticker->value}.webp"));
            // An uploaded file belongs to the number that sends it, and a new drawing is a new file.
            $key = 'sticker:'.$business->sender()->whatsapp_phone_number_id.':'.md5((string) $contents);
            $mediaId = Cache::remember($key, now()->addDays(self::KEEP_DAYS), fn (): string => $this->whatsApp->uploadMedia($business, (string) $contents, "{$sticker->value}.webp", 'image/webp'));

            if ($this->whatsApp->sendSticker($business, $customer, $mediaId, $sticker->value) === null) {
                Cache::forget($key);
            }
        } catch (Throwable $e) {
            logger()->warning('WhatsApp: sticker could not be sent', ['business_id' => $business->id, 'sticker' => $sticker->value, 'error' => $e->getMessage()]);
        }
    }
}
