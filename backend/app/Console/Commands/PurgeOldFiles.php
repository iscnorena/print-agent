<?php

namespace App\Console\Commands;

use App\Enums\LogoOrderStatus;
use App\Enums\LogoRenderStatus;
use App\Enums\OrderStatus;
use App\Enums\PrintJobStatus;
use App\Enums\TranslationStatus;
use App\Models\Business;
use App\Models\LogoOrder;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\Translation;
use App\Services\Bot\RaffleConversation;
use App\Services\Logos\LogoDesk;
use App\Services\PrintJobService;
use App\Services\Translations\TranslationDesk;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Customers' files are kept for each business's file_retention_days and then
 * deleted. Orders and jobs stay (names, pages, color, copies, totals) for statistics.
 */
#[Signature('files:purge')]
#[Description('Delete the customers\' files older than each business\'s retention, keeping the order details')]
class PurgeOldFiles extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(PrintJobService $jobs, TranslationDesk $translations, LogoDesk $logos): int
    {
        $disk = Storage::disk(config('printing.disk'));
        $orders = 0;
        $printJobs = 0;

        Business::query()->each(function (Business $business) use ($disk, $jobs, &$orders, &$printJobs): void {
            $before = now()->subDays(max(1, (int) $business->file_retention_days));

            // WhatsApp orders: their folder and every job's copy. A job still
            // waiting at the counter that long expires.
            $business->orders()
                ->where('status', OrderStatus::Confirmed)
                ->whereNull('files_deleted_at')
                ->where('confirmed_at', '<=', $before)
                ->with('printJobs')
                ->each(function (Order $order) use ($disk, $jobs, &$orders): void {
                    foreach ($order->printJobs as $job) {
                        if ($job->status === PrintJobStatus::Ready) {
                            $jobs->expire($job);
                        } elseif (in_array($job->status, [PrintJobStatus::Queued, PrintJobStatus::Printing], true)) {
                            continue; // About to print right now: next run.
                        } else {
                            $disk->delete(array_filter([$job->original_path, $job->pdf_path]));
                        }
                    }

                    $disk->deleteDirectory($order->storageDir());
                    $order->update(['files_deleted_at' => now(), 'images_pdf_path' => null]);
                    $orders++;
                });

            // Web and counter jobs that are done.
            PrintJob::query()
                ->forBusiness($business)
                ->whereNull('order_id')
                ->whereIn('status', [PrintJobStatus::Printed, PrintJobStatus::Failed, PrintJobStatus::Cancelled, PrintJobStatus::Expired])
                ->where('updated_at', '<=', $before)
                ->where(fn ($query) => $query->whereNotNull('pdf_path')->orWhereNotNull('original_path'))
                ->each(function (PrintJob $job) use ($disk, &$printJobs): void {
                    $disk->delete(array_filter([$job->original_path, $job->pdf_path]));
                    $job->forceFill(['original_path' => null, 'pdf_path' => null])->saveQuietly();
                    $printJobs++;
                });
        });

        self::purgeTranslations($translations);
        self::purgeLogos($logos);

        // Photos of raffles the customers left halfway: the bot forgets those in a day.
        foreach ($disk->allFiles(RaffleConversation::PHOTOS_DIR) as $path) {
            if ($disk->lastModified($path) < now()->subDays(2)->timestamp) {
                $disk->delete($path);
            }
        }

        $this->info("Deleted the files of {$orders} order(s) and {$printJobs} job(s).");

        return self::SUCCESS;
    }

    /**
     * Translations nobody accepted or paid are cancelled, unless a receipt waits to be checked; the files of the finished ones last as
     * long as any other at their shop. One that is paid and not delivered keeps its files.
     */
    private static function purgeTranslations(TranslationDesk $desk): void
    {
        Translation::query()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->whereIn('status', TranslationStatus::drafts())->where('updated_at', '<=', now()->subHours(config('whatsapp.purge_after_hours'))))
                ->orWhere(fn ($query) => $query->where('status', TranslationStatus::AwaitingPayment)->whereNull('receipt_at')->where('accepted_at', '<=', now()->subDays(TranslationDesk::PAYMENT_DAYS))))
            ->eachById(fn (Translation $translation) => $desk->cancel($translation));

        Translation::query()
            ->whereNull('files_deleted_at')
            ->whereIn('status', [TranslationStatus::Delivered, TranslationStatus::Cancelled])
            ->with('business')
            ->eachById(function (Translation $translation) use ($desk): void {
                $accepted = $translation->accepted_at !== null;
                $since = $translation->delivered_at ?? $translation->cancelled_at;
                // Never accepted: nothing to come back for.
                if (! $accepted || $since?->lte(now()->subDays(max(1, (int) $translation->business->file_retention_days)))) {
                    $desk->deleteFiles($translation);
                }
            });
    }

    /**
     * Logos and their videos, as long as any other file at their shop. Not while one is being made,
     * waits for its payment or is paid and not delivered.
     */
    private static function purgeLogos(LogoDesk $desk): void
    {
        LogoOrder::query()
            ->where('status', LogoOrderStatus::Chosen)
            ->whereNull('receipt_at')
            ->where('accepted_at', '<=', now()->subDays(LogoDesk::PAYMENT_DAYS))
            ->eachById(fn (LogoOrder $order) => $desk->cancel($order));

        LogoOrder::query()
            ->whereNull('files_deleted_at')
            ->whereNotIn('status', [LogoOrderStatus::Chosen, LogoOrderStatus::Paid])
            ->whereDoesntHave('renders', fn ($query) => $query->whereIn('status', LogoRenderStatus::pending()))
            ->with(['business', 'renders'])
            ->eachById(function (LogoOrder $order) use ($desk): void {
                $last = max($order->renders->max('finished_at') ?? $order->updated_at, $order->updated_at);
                if ($last->lte(now()->subDays(max(1, (int) $order->business->file_retention_days)))) {
                    $desk->deleteFiles($order);
                }
            });
    }
}
