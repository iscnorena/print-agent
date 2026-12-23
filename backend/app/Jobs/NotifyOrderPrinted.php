<?php

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Enums\PrintJobStatus;
use App\Enums\Sticker;
use App\Models\Order;
use App\Models\PrintJob;
use App\Services\Bot\Stickers;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Tells the customer their order is printed, once its last job is done.
 */
class NotifyOrderPrinted implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $orderId) {}

    public function handle(WhatsAppClient $whatsApp, Stickers $stickers): void
    {
        $order = Order::with(['printJobs', 'business', 'customer'])->find($this->orderId);

        if ($order === null || $order->status !== OrderStatus::Confirmed) {
            return;
        }

        if ($order->printJobs->contains(fn (PrintJob $job): bool => $job->status !== PrintJobStatus::Printed)) {
            return;
        }

        // A reprint marks jobs printed again: tell the customer only once.
        if (! Cache::add("order-printed-notified:{$order->id}", true, now()->addDays(30))) {
            return;
        }

        $text = "Tu impresión {$order->folio} ya está lista. Pasa por ella a {$order->business->name}.";

        if ($whatsApp->withinServiceWindow($order->business, $order->customer)) {
            $whatsApp->sendText($order->business, $order->customer, $text);
            $stickers->send($order->business, $order->customer, Sticker::Thanks);
        } else {
            // Outside the 24-hour window only a Meta-approved template may be sent.
            logger()->info('WhatsApp: order printed but the customer is outside the 24-hour window; not notified', ['order_id' => $order->id]);
        }
    }
}
