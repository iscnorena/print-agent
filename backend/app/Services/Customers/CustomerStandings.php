<?php

namespace App\Services\Customers;

use App\Enums\CustomerStanding;
use App\Enums\PrintJobStatus;
use App\Models\PrintJob;
use Illuminate\Support\Collection;

/**
 * How reliable each customer is at coming for what they order. A WhatsApp order
 * counts once however many files it has; a web upload counts on its own.
 * Picked up: charged or sent to the printer. Left behind: expired waiting.
 */
class CustomerStandings
{
    /**
     * @param  iterable<int|null>  $customerIds
     * @return array<int, array{standing: CustomerStanding, pickedUp: int, leftBehind: int}>
     */
    public function for(iterable $customerIds): array
    {
        $ids = collect($customerIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $jobs = PrintJob::query()
            ->whereIn('customer_id', $ids)
            ->whereNull('reprint_of_id')
            ->get(['id', 'customer_id', 'order_id', 'status', 'paid_at', 'queued_at']);

        $standings = [];
        foreach ($ids as $id) {
            $standings[$id] = ['standing' => CustomerStanding::New, 'pickedUp' => 0, 'leftBehind' => 0];
        }

        $jobs->groupBy('customer_id')->each(function (Collection $customerJobs, int $customerId) use (&$standings): void {
            $pickedUp = 0;
            $leftBehind = 0;
            $customerJobs->groupBy(fn (PrintJob $job): string => $job->order_id !== null ? "o{$job->order_id}" : "j{$job->id}")
                ->each(function (Collection $unit) use (&$pickedUp, &$leftBehind): void {
                    if ($unit->contains(fn (PrintJob $job): bool => $job->paid_at !== null || $job->queued_at !== null)) {
                        $pickedUp++;
                    } elseif ($unit->contains(fn (PrintJob $job): bool => $job->status === PrintJobStatus::Expired)) {
                        $leftBehind++;
                    }
                });

            $standings[$customerId] = [
                'standing' => CustomerStanding::fromCounts($pickedUp, $leftBehind),
                'pickedUp' => $pickedUp,
                'leftBehind' => $leftBehind,
            ];
        });

        return $standings;
    }
}
