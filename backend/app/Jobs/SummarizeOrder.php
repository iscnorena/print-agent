<?php

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs a few seconds after each file arrives. Only the run after the last
 * file of a burst replies, so several files get one message.
 */
class SummarizeOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $orderId) {}

    public function handle(WhatsAppClient $whatsApp): void
    {
        $order = Order::with(['files', 'business', 'customer'])->find($this->orderId);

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

        $whatsApp->sendText($order->business, $order->customer, self::message($order));
        $order->update(['summarized_at' => now()]);
    }

    public static function message(Order $order): string
    {
        $count = $order->files->count();
        $lines = collect($order->filesSummary())->map(fn (string $line): string => "• {$line}")->implode("\n");
        $intro = $count === 1 ? 'Recibí tu archivo:' : "Recibí {$count} archivos para un solo pedido:";

        return "{$intro}\n{$lines}\n\nSi te falta alguno, mándamelo ahora y lo agrego al mismo pedido.";
    }
}
