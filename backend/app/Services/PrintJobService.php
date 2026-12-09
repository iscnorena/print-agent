<?php

namespace App\Services;

use App\Enums\Channel;
use App\Enums\Duplex;
use App\Enums\Paper;
use App\Enums\PaperSize;
use App\Enums\PrinterStatus;
use App\Enums\PrintJobStatus;
use App\Enums\PrintMode;
use App\Enums\ReprintReason;
use App\Exceptions\InvalidStatusTransition;
use App\Jobs\NotifyOrderPrinted;
use App\Jobs\NotifyPrintFailed;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Documents\PreparedUpload;
use App\Services\Orders\OrderSubmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only place where print job statuses change. Every channel (WhatsApp,
 * web, app, kiosk) and the agent API go through here.
 */
class PrintJobService
{
    /**
     * Move a job to a new status, enforcing the allowed transitions.
     *
     * The row is locked so two concurrent requests (e.g. an agent retrying
     * "printing") can never both win the same transition.
     *
     * @throws InvalidStatusTransition
     */
    public function transition(PrintJob $job, PrintJobStatus $to, ?string $errorMessage = null): PrintJob
    {
        return DB::transaction(function () use ($job, $to, $errorMessage): PrintJob {
            $locked = PrintJob::query()->lockForUpdate()->findOrFail($job->id);

            if (! $locked->status->canTransitionTo($to)) {
                throw new InvalidStatusTransition($locked, $to);
            }

            $locked->status = $to;
            $locked->error_message = $to === PrintJobStatus::Failed ? $errorMessage : null;

            $timestampColumn = match ($to) {
                PrintJobStatus::Confirmed => 'confirmed_at',
                PrintJobStatus::Ready => 'ready_at',
                PrintJobStatus::Queued => 'queued_at',
                PrintJobStatus::Printed => 'printed_at',
                default => null,
            };

            if ($timestampColumn !== null) {
                $locked->{$timestampColumn} = now();
            }

            $locked->save();

            // The customer hears "it's ready" once the order's last job is printed.
            if ($to === PrintJobStatus::Printed && $locked->order_id !== null) {
                NotifyOrderPrinted::dispatch($locked->order_id)->afterCommit();
            }
            if ($to === PrintJobStatus::Failed) {
                NotifyPrintFailed::dispatch($locked->id)->afterCommit();
            }

            return $job->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Store a file and send it straight to a printer, skipping the customer flow
     * (operator upload, test command). The operator is present, so print_mode does not apply.
     *
     * @param  array{copies?: int, color?: bool, duplex?: Duplex, page_range?: ?string}  $options
     */
    public function queueDirect(Printer $printer, PreparedUpload $upload, Channel $channel, array $options = []): PrintJob
    {
        $job = $this->newJob($printer->location, $upload, $channel, $options);
        $job->printer()->associate($printer);
        $job->status = PrintJobStatus::Confirmed;
        $job->save();
        $job->assignFolio();

        return $this->queue($job);
    }

    /**
     * An operator's upload that needs oficio paper: it waits in "ready" so they can
     * choose the paper and load it before it prints.
     *
     * @param  array{copies?: int, color?: bool, duplex?: Duplex, page_range?: ?string}  $options
     */
    public function holdDirect(Printer $printer, PreparedUpload $upload, Channel $channel, array $options = []): PrintJob
    {
        $job = $this->newJob($printer->location, $upload, $channel, $options);
        $job->printer()->associate($printer);
        $job->status = PrintJobStatus::Confirmed;
        $job->save();
        $job->assignFolio();

        return $this->transition($job, PrintJobStatus::Ready);
    }

    /**
     * A customer sent a file with their print options already chosen: confirm it
     * so it gets a folio and follows the location's print mode (manual = waits in "ready").
     *
     * @param  array{copies?: int, color?: bool, duplex?: Duplex, page_range?: ?string}  $options
     */
    public function submitForCustomer(Location $location, Customer $customer, PreparedUpload $upload, Channel $channel, array $options = []): PrintJob
    {
        $job = $this->newJob($location, $upload, $channel, $options);
        $job->customer()->associate($customer);
        $job->status = PrintJobStatus::Quoted;
        $job->save();

        return $this->confirm($job);
    }

    /**
     * Print a printed job again at no charge (jam, smudged sheet…), with the same
     * options. Given pages, only those of the ones it printed, once each. The
     * original stays as it was; the reprint keeps the reason.
     *
     * @param  list<int>|null  $pages
     */
    public function reprint(PrintJob $original, ReprintReason $reason, ?User $user, ?array $pages = null): PrintJob
    {
        if ($original->status !== PrintJobStatus::Printed) {
            throw new RuntimeException("Job {$original->id} was not printed; it cannot be reprinted.");
        }

        $selected = $pages === null ? null : array_values(array_intersect($original->printedPages(), $pages));
        if ($selected === []) {
            throw new InvalidArgumentException("Job {$original->id} does not print any of those pages.");
        }

        $disk = Storage::disk(config('printing.disk'));
        $pdfPath = 'print-jobs/'.Order::month(now()).'/'.Str::uuid().'.pdf';
        $disk->copy($original->pdf_path, $pdfPath);

        $job = $original->replicate([
            'folio', 'original_path', 'status', 'error_message', 'confirmed_at', 'ready_at', 'paid_at', 'queued_at', 'printed_at',
        ]);
        $job->fill([
            'pdf_path' => $pdfPath,
            'price' => 0,
            'reprint_of_id' => $original->id,
            'reprint_reason' => $reason,
            'reprinted_by' => $user?->id,
        ]);
        if ($selected !== null) {
            $job->page_range = OrderSubmission::ranges($selected);
            $job->copies = 1;
        }
        // The original printer may be switched off since; then the location's active one prints it.
        $printer = $original->printer?->status === PrinterStatus::Active ? $original->printer : $original->location->defaultPrinter();
        $job->printer_id = $printer?->id;
        if ($printer !== null && ! $printer->supports_duplex) {
            $job->duplex = Duplex::Simplex;
        }
        if ($printer !== null && ! $printer->supportsOficio()) {
            $job->paper = Paper::Letter;
        }
        $job->status = PrintJobStatus::Confirmed;
        $job->save();

        return $this->queue($job);
    }

    /**
     * One job of a WhatsApp order: some pages of one of its PDFs, all in color or
     * all in grayscale. The order carries the folio, so the job gets none.
     */
    public function submitForOrder(Order $order, string $sourcePath, string $name, int $totalPages, ?string $pageRange, bool $color, float $price, ?PaperSize $pageSize = null, ?int $copies = null): PrintJob
    {
        $disk = Storage::disk(config('printing.disk'));
        $pdfPath = 'print-jobs/'.Order::month(now()).'/'.Str::uuid().'.pdf';
        $disk->copy($sourcePath, $pdfPath);

        $job = new PrintJob([
            'channel' => Channel::WhatsApp,
            'original_name' => $name,
            'pdf_path' => $pdfPath,
            'total_pages' => $totalPages,
            'page_range' => $pageRange,
            'copies' => $copies ?? max(1, (int) $order->copies),
            'color' => $color,
            'duplex' => Duplex::Simplex,
            'page_size' => $pageSize,
            'price' => $price,
        ]);
        $job->order()->associate($order);
        $job->location()->associate($order->location);
        $job->customer()->associate($order->customer);
        $job->status = PrintJobStatus::Quoted;
        $job->save();

        return $this->confirm($job, assignFolio: false);
    }

    /**
     * Customer accepted the quote: assign a folio and apply the location's print mode.
     */
    public function confirm(PrintJob $job, bool $assignFolio = true): PrintJob
    {
        $this->transition($job, PrintJobStatus::Confirmed);

        if ($assignFolio) {
            $job->assignFolio();
        }

        $queueNow = match ($job->location->print_mode) {
            PrintMode::Manual => false,
            PrintMode::AutoIfPaid => $job->paid_at !== null,
            PrintMode::Auto => true,
        };

        return $queueNow ? $this->queue($job) : $this->transition($job, PrintJobStatus::Ready);
    }

    /**
     * Record payment. With "auto_if_paid" a job waiting in "ready" is queued right away.
     */
    public function markPaid(PrintJob $job): PrintJob
    {
        $job->paid_at ??= now();
        $job->save();

        if ($job->status === PrintJobStatus::Ready && $job->location->print_mode === PrintMode::AutoIfPaid) {
            return $this->queue($job);
        }

        return $job;
    }

    /**
     * Send a job to its printer. Used by auto modes and by the operator's "Imprimir" button.
     */
    public function queue(PrintJob $job): PrintJob
    {
        if ($job->printer_id === null) {
            $printer = $job->location->defaultPrinter()
                ?? throw new RuntimeException("Location {$job->location_id} has no active printer.");

            $job->printer()->associate($printer);
            $job->save();
        }

        return $this->transition($job, PrintJobStatus::Queued);
    }

    /**
     * Expire a job that was never picked up and delete its files.
     */
    public function expire(PrintJob $job): PrintJob
    {
        $this->transition($job, PrintJobStatus::Expired);

        $paths = array_filter([$job->original_path, $job->pdf_path]);
        Storage::disk(config('printing.disk'))->delete($paths);

        return $job;
    }

    /**
     * Store the PDF (and the file it was converted from, if any) and build an unsaved job
     * with the given print options and its price.
     *
     * @param  array{copies?: int, color?: bool, duplex?: Duplex, page_range?: ?string}  $options
     */
    private function newJob(Location $location, PreparedUpload $upload, Channel $channel, array $options): PrintJob
    {
        $disk = Storage::disk(config('printing.disk'));
        $path = 'print-jobs/'.Order::month(now()).'/'.Str::uuid();
        $disk->put("{$path}.pdf", $upload->pdf);
        $originalPath = null;
        if ($upload->original !== null) {
            $originalPath = "{$path}-original.{$upload->original['extension']}";
            $disk->put($originalPath, $upload->original['contents']);
        }

        $job = new PrintJob([
            'channel' => $channel,
            'original_name' => $upload->name,
            'original_path' => $originalPath,
            'pdf_path' => "{$path}.pdf",
            'total_pages' => $upload->pages(),
            'page_color_areas' => $upload->areas,
            'page_size' => $upload->pageSize,
            'page_range' => $options['page_range'] ?? null,
            'copies' => max(1, $options['copies'] ?? 1),
            'color' => $options['color'] ?? false,
            'duplex' => $options['duplex'] ?? Duplex::Simplex,
        ]);
        $job->location()->associate($location);
        $job->price = $job->quote();

        return $job;
    }
}
