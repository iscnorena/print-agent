<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\Alerts\TelegramClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells a shop served by another shop's bot, by Telegram, that an order arrived
 * for it to price and print at its counter.
 */
class NotifyShopOfOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $orderId) {}

    public function handle(TelegramClient $telegram): void
    {
        $order = Order::with(['business', 'customer', 'files'])->find($this->orderId);
        if ($order === null || $order->folio === null || ! $telegram->enabled()) {
            return;
        }

        $customer = trim(($order->customer->profile_name ?: 'Sin nombre').' · '.$order->customer->formattedPhone(), ' ·');
        $text = "Nuevo pedido por WhatsApp\n"
            ."Folio {$order->folio} · {$customer}\n"
            .implode(', ', $order->filesSummary())."\n"
            .$order->optionsSummary().($order->paper_note !== null ? " · papel {$order->paper_note}" : '')."\n\n"
            .'Ponle precio en el mostrador: '.$order->business->url('/print');

        foreach ($order->business->telegram_chat_ids ?? [] as $chat) {
            $telegram->send($chat, $text);
        }
    }
}
