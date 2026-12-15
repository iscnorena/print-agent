<?php

namespace App\Services\Orders;

use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\Paper;
use App\Enums\PrintJobStatus;
use App\Enums\ReprintReason;
use App\Models\Order;
use App\Models\OrderFile;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Documents\PdfEditor;
use App\Services\PrintJobService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * What the counter does with a WhatsApp order: charge and print it, print it
 * again, or hand over its files to print by hand.
 */
class OrderCounter
{
    public function __construct(private PrintJobService $jobs) {}

    /**
     * The customer paid: record what was charged (the quote, or an adjusted
     * amount) and send every waiting job to the printer, on the paper they loaded.
     */
    public function chargeAndPrint(Order $order, float $charged, Paper $paper = Paper::Letter): void
    {
        DB::transaction(function () use ($order, $charged, $paper): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $waiting = $locked->printJobs()->where('status', PrintJobStatus::Ready)->whereNull('reprint_of_id')->get();

            if ($locked->status !== OrderStatus::Confirmed || $waiting->isEmpty()) {
                throw new RuntimeException("Order {$order->folio} is not waiting to be printed.");
            }

            $locked->update([
                'charged_total' => round($charged, 2) === round((float) $locked->total, 2) && $locked->business->showsPrices() ? null : round($charged, 2),
                'paid_at' => now(),
            ]);

            $waiting->each(function (PrintJob $job) use ($paper): void {
                $job->paid_at = now();
                $job->paper = $paper;
                $job->save();
                $this->jobs->queue($job);
            });
        });
    }

    /**
     * A counter without a printer on the platform: the customer paid and the shop
     * prints the order by hand from "Abrir para imprimir". The customer is there,
     * so nobody is told by WhatsApp.
     */
    public function chargeByHand(Order $order, float $charged): void
    {
        DB::transaction(function () use ($order, $charged): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $waiting = $locked->printJobs()->where('status', PrintJobStatus::Ready)->whereNull('reprint_of_id')->get();

            if ($locked->status !== OrderStatus::Confirmed || $waiting->isEmpty()) {
                throw new RuntimeException("Order {$order->folio} is not waiting to be printed.");
            }

            $locked->update([
                'charged_total' => round($charged, 2) === round((float) $locked->total, 2) && $locked->business->showsPrices() ? null : round($charged, 2),
                'paid_at' => now(),
            ]);

            $waiting->each(function (PrintJob $job): void {
                $job->paid_at = now();
                $job->save();
                $this->jobs->transition($job, PrintJobStatus::Printed, notifyCustomer: false);
            });
        });
    }

    /**
     * Every PDF the order prints, in one file to open in the browser and print.
     *
     * @throws RuntimeException when its files were already deleted
     */
    public function printable(Order $order): string
    {
        $disk = Storage::disk(config('printing.disk'));
        $paths = $order->printJobs
            ->whereNull('reprint_of_id')
            ->sortBy('id')
            ->filter(fn (PrintJob $job): bool => $job->pdf_path !== null && $disk->exists($job->pdf_path))
            ->map(fn (PrintJob $job): string => $disk->path($job->pdf_path))
            ->values()
            ->all();

        if ($order->files_deleted_at !== null || $paths === []) {
            throw new RuntimeException("The files of order {$order->folio} were already deleted.");
        }

        return count($paths) === 1 ? (string) file_get_contents($paths[0]) : app(PdfEditor::class)->merge($paths);
    }

    /**
     * Print the whole order again at no charge, with the reason for the waste report.
     *
     * @return int jobs sent again
     */
    /**
     * Print the order again at no charge. Given pages per document (by its place
     * in documents()), only those; a document left out is not reprinted.
     *
     * @param  array<int, list<int>>|null  $pagesByDocument
     */
    public function reprint(Order $order, ReprintReason $reason, ?User $user, ?array $pagesByDocument = null): int
    {
        $order->load('printJobs');
        if (! $order->canBeReprinted()) {
            throw new RuntimeException("Order {$order->folio} cannot be reprinted.");
        }

        return DB::transaction(function () use ($order, $reason, $user, $pagesByDocument): int {
            $count = 0;
            foreach (self::documents($order) as $index => $document) {
                $pages = $pagesByDocument === null ? null : ($pagesByDocument[$index] ?? []);
                foreach ($document['jobs'] as $job) {
                    if ($pages !== null && array_intersect($job->printedPages(), $pages) === []) {
                        continue;
                    }
                    $this->jobs->reprint($job, $reason, $user, $pages);
                    $count++;
                }
            }

            if ($count === 0) {
                throw new InvalidArgumentException("Order {$order->folio} does not print any of those pages.");
            }

            return $count;
        });
    }

    /**
     * The order's documents as the counter sees them: each file (or the photo
     * sheets) with the pages printed of it and the jobs that print them. Older
     * orders may have a PDF split in color and grayscale jobs: it is one document.
     *
     * @return list<array{name: string, pages: list<int>, jobs: Collection<int, PrintJob>}>
     */
    public static function documents(Order $order): array
    {
        return $order->printJobs
            ->whereNull('reprint_of_id')
            ->sortBy('id')
            ->groupBy(fn (PrintJob $job): string => (string) $job->original_name)
            ->map(fn (Collection $jobs, string $name): array => [
                'name' => $name,
                'pages' => $jobs->flatMap(fn (PrintJob $job): array => $job->printedPages())->unique()->sort()->values()->all(),
                'jobs' => $jobs->values(),
            ])
            ->values()
            ->all();
    }

    /**
     * Documents of an order or of one job for the reprint dialog: name and pages, e.g. "1-10".
     *
     * @return list<array{name: string, pages: string}>
     */
    public static function reprintChoices(Order|PrintJob $subject): array
    {
        $documents = $subject instanceof Order
            ? self::documents($subject)
            : [['name' => (string) $subject->original_name, 'pages' => $subject->printedPages()]];

        return array_map(fn (array $document): array => [
            'name' => $document['name'],
            'pages' => OrderSubmission::ranges($document['pages']),
        ], $documents);
    }

    /**
     * The customer's files to print by hand: one file as is, several in a ZIP
     * (with the photo sheets the bot made, when there are photos).
     *
     * @return array{path: string, name: string, temporary: bool} a local file to send
     */
    public function download(Order $order): array
    {
        $disk = Storage::disk(config('printing.disk'));
        $files = $order->files->filter(fn (OrderFile $file): bool => $disk->exists($file->path))->values();

        if ($order->files_deleted_at !== null || $files->isEmpty()) {
            throw new RuntimeException("The files of order {$order->folio} were already deleted.");
        }

        $sheets = $order->images_pdf_path !== null && $disk->exists($order->images_pdf_path) ? $order->images_pdf_path : null;

        // A Word or Excel file (or a PDF that was not letter) goes with the PDF that prints.
        if ($files->count() === 1 && $sheets === null && $files->first()->pdf_path === null) {
            $file = $files->first();

            return ['path' => $disk->path($file->path), 'name' => self::fileName($file, 1), 'temporary' => false];
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'order-zip-');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::OVERWRITE);

        foreach ($files as $index => $file) {
            $zip->addFile($disk->path($file->path), self::fileName($file, $index + 1));
            if ($file->pdf_path !== null && $disk->exists($file->pdf_path)) {
                $zip->addFile($disk->path($file->pdf_path), pathinfo(self::fileName($file, $index + 1), PATHINFO_FILENAME).($file->kind === OrderFileKind::Pdf ? '-carta.pdf' : '.pdf'));
            }
        }
        if ($sheets !== null) {
            $zip->addFile($disk->path($sheets), "fotos-{$order->images_per_sheet}-por-hoja.pdf");
        }
        $zip->close();

        return ['path' => $zipPath, 'name' => "pedido-{$order->folio}.zip", 'temporary' => true];
    }

    /**
     * A readable, unique name inside the ZIP: the customer's own, or "foto-3.jpg".
     */
    private static function fileName(OrderFile $file, int $number): string
    {
        $extension = $file->kind->extension($file->mime, $file->original_name);

        if ($file->kind === OrderFileKind::Image || $file->original_name === null) {
            return ($file->kind === OrderFileKind::Image ? 'foto' : 'documento')."-{$number}.{$extension}";
        }

        $name = Str::of(pathinfo($file->original_name, PATHINFO_FILENAME))->ascii()->replaceMatches('/[^A-Za-z0-9._ -]/', '')->trim()->limit(80, '');

        return "{$number}-".($name->isEmpty() ? 'documento' : $name).".{$extension}";
    }
}
