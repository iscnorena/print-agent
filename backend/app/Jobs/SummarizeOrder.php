<?php

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Bot\OrderConversation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Runs a few seconds after each file arrives. Only the run after the last
 * file of a burst replies and starts the questions, so several files get one answer.
 */
class SummarizeOrder implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public function __construct(public int $orderId) {}

    public function handle(OrderConversation $conversation): void
    {
        $order = Order::with(['files', 'business', 'customer', 'location'])->find($this->orderId);

        if ($order === null || $order->status !== OrderStatus::Collecting || $order->last_file_at === null) {
            return;
        }

        // A newer file arrived; the run it scheduled will answer instead.
        $quietSince = now()->subSeconds(max(0, config('whatsapp.collect_seconds') - 1));
        if ($order->last_file_at->gt($quietSince)) {
            return;
        }

        // Already answered for these files.
        if ($order->summarized_at !== null && $order->summarized_at->gte($order->last_file_at)) {
            return;
        }

        // Same lock as incoming messages, so an answer and this start never cross.
        // The customer belongs to the shop whose bot talks to them, also when the order is another shop's.
        Cache::lock("whatsapp-customer:{$order->customer->business_id}:{$order->customer->wa_id}", 150)
            ->block(30, fn () => $conversation->start($order));
    }
}
