<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Bot\OrderConversation;
use App\Services\Orders\OrderSubmission;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Unanswered WhatsApp orders, counted from the customer's last message:
 * a reminder before WhatsApp's 24-hour window closes, "abandoned" (files
 * kept) once it closes, and the files deleted after a few days.
 */
#[Signature('orders:follow-up')]
#[Description('Remind customers who stopped answering, mark their orders abandoned and delete old files')]
class FollowUpOrders extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(OrderConversation $conversation, OrderSubmission $submission): int
    {
        $reminded = $this->remind($conversation);
        $abandoned = $this->abandon();
        $expired = $this->purge($submission);

        $this->info("{$reminded} reminded, {$abandoned} abandoned, {$expired} expired.");

        return self::SUCCESS;
    }

    /**
     * While the window is still open, once per silence.
     */
    private function remind(OrderConversation $conversation): int
    {
        $count = 0;

        Order::query()
            ->with(['files', 'business', 'customer', 'location'])
            ->whereIn('status', OrderStatus::open())
            ->where('last_message_at', '<=', now()->subHours(config('whatsapp.remind_after_hours')))
            ->where('last_message_at', '>', now()->subHours(config('whatsapp.abandon_after_hours')))
            ->where(fn ($query) => $query->whereNull('reminded_at')->orWhereColumn('reminded_at', '<', 'last_message_at'))
            ->each(function (Order $order) use ($conversation, &$count): void {
                $order->update(['reminded_at' => now()]);

                try {
                    $conversation->remind($order);
                    $count++;
                } catch (Throwable $e) {
                    logger()->error('WhatsApp: reminder failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                }
            });

        return $count;
    }

    /**
     * The window closed without an answer: nothing more can be sent for free.
     */
    private function abandon(): int
    {
        return Order::query()
            ->whereIn('status', OrderStatus::open())
            ->where('last_message_at', '<=', now()->subHours(config('whatsapp.abandon_after_hours')))
            ->update(['status' => OrderStatus::Abandoned, 'abandoned_at' => now()]);
    }

    /**
     * Abandoned long enough: delete the customer's files.
     */
    private function purge(OrderSubmission $submission): int
    {
        $count = 0;

        Order::query()
            ->where('status', OrderStatus::Abandoned)
            ->where('last_message_at', '<=', now()->subHours(config('whatsapp.purge_after_hours')))
            ->each(function (Order $order) use ($submission, &$count): void {
                $submission->cancel($order, OrderStatus::Expired);
                $count++;
            });

        return $count;
    }
}
