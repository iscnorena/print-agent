<?php

namespace App\Services\Alerts;

use App\Models\Business;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;

/**
 * Reads what people sent to the bot: "/start <code>" (from the counter's link)
 * subscribes that chat to its shop's alerts, "/stop" unsubscribes it.
 */
class TelegramLinker
{
    private const OFFSET_KEY = 'telegram-updates-offset';

    public function __construct(private TelegramClient $telegram) {}

    public function poll(): int
    {
        if (! $this->telegram->enabled()) {
            return 0;
        }

        try {
            $updates = $this->telegram->updates((int) Cache::get(self::OFFSET_KEY, 0));
        } catch (ConnectionException|RequestException $e) {
            logger()->warning('Telegram updates not read', ['error' => $this->telegram->safeError($e)]);

            return 0;
        }

        foreach ($updates as $update) {
            Cache::forever(self::OFFSET_KEY, (int) $update['update_id'] + 1);
            $chat = $update['message']['chat']['id'] ?? null;
            $text = trim((string) ($update['message']['text'] ?? ''));
            if ($chat === null) {
                continue;
            }

            if (preg_match('/^\/start\s+([A-Za-z0-9]{10,40})$/', $text, $match) === 1) {
                $this->subscribe($chat, $match[1]);
            } elseif ($text === '/stop') {
                $this->unsubscribe($chat);
            } else {
                $this->telegram->send($chat, 'Para recibir avisos, abre el enlace "Conectar mi Telegram" en el mostrador de tu papelería. Escribe /stop para dejar de recibirlos.');
            }
        }

        return count($updates);
    }

    private function subscribe(int|string $chat, string $code): void
    {
        $business = Business::firstWhere('telegram_link_code', $code);
        if ($business === null) {
            $this->telegram->send($chat, 'Ese enlace ya no sirve. Ábrelo otra vez desde el mostrador.');

            return;
        }

        $business->update(['telegram_chat_ids' => array_values(array_unique([...$business->telegram_chat_ids ?? [], (string) $chat]))]);
        if ($business->isHosted()) {
            $this->telegram->send($chat, "Listo. Te avisaré aquí cuando llegue un pedido nuevo para {$business->name}. Escribe /stop para dejar de recibir avisos.");

            return;
        }
        $this->telegram->send($chat, "Listo. Te avisaré aquí cuando una impresora de {$business->name} deje de funcionar y cuando vuelva, en el horario de la papelería ({$business->hoursText()}). Escribe /stop para dejar de recibir avisos.");
    }

    private function unsubscribe(int|string $chat): void
    {
        Business::query()->whereNotNull('telegram_chat_ids')->each(function (Business $business) use ($chat): void {
            $chats = array_values(array_diff($business->telegram_chat_ids ?? [], [(string) $chat]));
            $business->update(['telegram_chat_ids' => $chats ?: null]);
        });
        $this->telegram->send($chat, 'Ya no recibirás avisos. Para volver, abre el enlace desde el mostrador.');
    }
}
