<?php

namespace App\Console\Commands;

use App\Enums\TranslationStatus;
use App\Models\Customer;
use App\Models\Translation;
use App\Models\WhatsAppMessage;
use App\Services\Bot\TranslationConversation;
use App\Services\WhatsApp\WhatsAppClient;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * WhatsApp only lets the bot write within 24 hours of the customer's last message, and a translation
 * takes a day. Before that closes, ask with a button whether to send it there: tapping it opens 24 more.
 */
#[Signature('translations:keep-windows')]
#[Description('Ask customers waiting for a translation to keep the WhatsApp chat open before it closes')]
class KeepTranslationWindows extends Command
{
    private const ASK_AFTER_HOURS = 20;

    /** Local hours in which the bot may write first; what falls at night goes out the evening before. */
    private const FROM_HOUR = 8;

    private const UNTIL_HOUR = 21;

    private const EVENING_HOUR = 20;

    public function handle(WhatsAppClient $whatsApp): int
    {
        $hour = now(config('printing.display_timezone'))->hour;
        if ($hour < self::FROM_HOUR || $hour >= self::UNTIL_HOUR) {
            return self::SUCCESS;
        }

        $asked = Translation::query()
            ->where('status', TranslationStatus::InProgress)
            ->with(['customer', 'business.host'])
            ->orderBy('id')
            ->get()
            ->groupBy('customer_id')
            ->filter(fn (Collection $translations): bool => $this->askCustomer($translations, $whatsApp))
            ->count();
        $this->info("Asked {$asked} customer(s).");

        return self::SUCCESS;
    }

    /**
     * One question per customer, however many translations they wait for.
     *
     * @param  Collection<int, Translation>  $translations
     */
    private function askCustomer(Collection $translations, WhatsAppClient $whatsApp): bool
    {
        /** @var Translation $first */
        $first = $translations->first();
        $last = self::lastMessageAt($first->customer, $first->business->sender()->id);
        if ($last === null || now()->lt(self::askAt($last)) || ! $whatsApp->withinServiceWindow($first->business, $first->customer)) {
            return false;
        }
        // Already asked since they last wrote.
        if ($translations->contains(fn (Translation $translation): bool => $translation->window_asked_at?->gte($last) ?? false)) {
            return false;
        }

        $folios = $translations->pluck('folio')->implode(', ');
        $sent = $whatsApp->sendButtons(
            $first->business,
            $first->customer,
            ($translations->count() === 1 ? "Tu traducción *{$folios}* va en camino." : "Tus traducciones *{$folios}* van en camino.")
                .' ¿Te la mando por aquí en cuanto quede? WhatsApp solo me deja escribirte si me contestas.',
            [TranslationConversation::KEEP => 'Sí, mándamela'],
        );
        if ($sent === null) {
            return false;
        }
        $translations->each(fn (Translation $translation) => $translation->update(['window_asked_at' => now()]));

        return true;
    }

    /**
     * 20 hours after their last message, or at 8 pm before it when that falls at night.
     */
    public static function askAt(CarbonInterface $lastMessage): CarbonInterface
    {
        $at = $lastMessage->copy()->timezone(config('printing.display_timezone'))->addHours(self::ASK_AFTER_HOURS);
        if ($at->hour >= self::UNTIL_HOUR) {
            return $at->setTime(self::EVENING_HOUR, 0);
        }

        return $at->hour < self::FROM_HOUR ? $at->subDay()->setTime(self::EVENING_HOUR, 0) : $at;
    }

    private static function lastMessageAt(Customer $customer, int $senderId): ?CarbonInterface
    {
        return WhatsAppMessage::query()
            ->where('business_id', $senderId)
            ->where('customer_id', $customer->id)
            ->where('direction', 'in')
            ->latest('created_at')
            ->first()?->created_at;
    }
}
