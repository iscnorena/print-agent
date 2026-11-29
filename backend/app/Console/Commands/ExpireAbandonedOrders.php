<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Orders\OrderSubmission;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('orders:expire-abandoned')]
#[Description('Cancel WhatsApp orders the customer stopped answering and delete their files')]
class ExpireAbandonedOrders extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(OrderSubmission $submission, WhatsAppClient $whatsApp): int
    {
        $hours = config('whatsapp.abandon_hours');
        $count = 0;

        Order::query()
            ->with(['business', 'customer'])
            ->whereIn('status', OrderStatus::open())
            ->where('updated_at', '<', now()->subHours($hours))
            ->each(function (Order $order) use ($submission, $whatsApp, &$count): void {
                $submission->cancel($order, OrderStatus::Expired);
                $count++;

                if ($whatsApp->withinServiceWindow($order->business, $order->customer)) {
                    $whatsApp->sendText($order->business, $order->customer, 'Cancelé tu pedido porque no recibí respuesta. Si todavía lo necesitas, mándame tus archivos otra vez.');
                }
            });

        $this->info("{$count} abandoned order(s) expired.");

        return self::SUCCESS;
    }
}
