<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Services\Bot\RaffleConversation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Runs a few seconds after each photo of a raffle's prize. Only the run after
 * the last one answers, so several photos get one reply.
 */
class AskAboutRafflePhotos implements ShouldQueue
{
    use Queueable;

    // A question must not be duplicated by a retry.
    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $customerId, public string $lastPhoto) {}

    public function handle(RaffleConversation $raffles): void
    {
        $customer = Customer::with('business')->find($this->customerId);
        if ($customer === null) {
            return;
        }

        // Same lock as incoming messages, so an answer and this question never cross.
        Cache::lock("whatsapp-customer:{$customer->business_id}:{$customer->wa_id}", 150)
            ->block(30, fn () => $raffles->photosStopped($customer->business, $customer, $this->lastPhoto));
    }
}
