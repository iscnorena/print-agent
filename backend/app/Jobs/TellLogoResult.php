<?php

namespace App\Jobs;

use App\Models\LogoRender;
use App\Services\Bot\LogoConversation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Sends the customer their sample, or what went wrong, outside the worker's request.
 */
class TellLogoResult implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $renderId) {}

    public function handle(LogoConversation $conversation): void
    {
        $customer = LogoRender::with('order.customer')->find($this->renderId)?->order->customer;
        if ($customer === null) {
            return;
        }

        // Same lock as incoming messages, so an answer and the sample never cross.
        $told = Cache::lock("whatsapp-customer:{$customer->business_id}:{$customer->wa_id}", 150)
            ->block(30, fn (): bool => $conversation->tell(LogoRender::with(['order.business', 'order.provider', 'order.customer'])->findOrFail($this->renderId)));
        if (! $told) {
            // Meta failed. After the last try it goes out with the customer's next message.
            $this->release(60);
        }
    }
}
