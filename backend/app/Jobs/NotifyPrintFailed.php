<?php

namespace App\Jobs;

use App\Models\PrintJob;
use App\Services\Alerts\PrinterWatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells the shop's phones that a job could not be printed.
 */
class NotifyPrintFailed implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $jobId) {}

    public function handle(PrinterWatch $watch): void
    {
        $job = PrintJob::with('location.business')->find($this->jobId);
        if ($job !== null) {
            $watch->jobFailed($job);
        }
    }
}
