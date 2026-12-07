<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\PageClass;
use App\Models\Order;
use App\Services\PrintJobService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The end of an order: confirmed (folio and print jobs) or cancelled (files deleted).
 */
class OrderSubmission
{
    public function __construct(private OrderPricer $pricer, private PrintJobService $jobs) {}

    /**
     * Turn the order into print jobs following the location's print mode. Each
     * PDF becomes up to two jobs: its color pages, and its gray pages printed in
     * grayscale so black stays black.
     */
    public function confirm(Order $order): Order
    {
        $order->loadMissing(['files', 'business', 'location', 'customer']);
        $quote = $this->pricer->quote($order);
        DB::transaction(function () use ($order, $quote): void {
            foreach ($this->pricer->printables($order) as $printable) {
                $copies = $printable->copiesFor((int) $order->copies);
                $pages = [1 => [], 0 => []];
                $amounts = [1 => 0.0, 0 => 0.0];

                foreach ($printable->areas as $index => $area) {
                    $class = PageClass::of($area, (bool) $order->color);
                    $inColor = (int) $class->printsInColor();
                    $pages[$inColor][] = $index + 1;
                    $amounts[$inColor] += $this->pricer->price($order, $class, $printable);
                }

                foreach ([1, 0] as $inColor) {
                    if ($pages[$inColor] === []) {
                        continue;
                    }

                    $this->jobs->submitForOrder(
                        $order,
                        $printable->path,
                        $printable->name,
                        $printable->pages(),
                        count($pages[$inColor]) === $printable->pages() ? null : self::ranges($pages[$inColor]),
                        (bool) $inColor,
                        round($amounts[$inColor] * $copies, 2),
                        $printable->pageSize,
                        $copies,
                    );
                }
            }

            $phone = $order->customer->phone;
            $order->update([
                'folio' => $phone === null ? (string) $order->id : $order->id.'-'.substr($phone, -4),
                'total' => $quote->total(),
                'status' => OrderStatus::Confirmed,
                'step' => null,
                'confirmed_at' => now(),
            ]);
        });

        return $order;
    }

    /**
     * The customer called it off (or never answered): forget the order and its files.
     */
    public function cancel(Order $order, OrderStatus $status = OrderStatus::Cancelled): void
    {
        Storage::disk(config('printing.disk'))->deleteDirectory($order->storageDir());

        $order->update([
            'status' => $status,
            'step' => null,
            'images_pdf_path' => null,
            'cancelled_at' => now(),
        ]);
    }

    /**
     * Page numbers as a range the agent understands: [1, 2, 3, 5] → "1-3,5".
     *
     * @param  list<int>  $pages
     */
    public static function ranges(array $pages): string
    {
        $ranges = [];
        $start = $previous = null;

        foreach ($pages as $page) {
            if ($start === null) {
                $start = $previous = $page;
            } elseif ($page === $previous + 1) {
                $previous = $page;
            } else {
                $ranges[] = $start === $previous ? "{$start}" : "{$start}-{$previous}";
                $start = $previous = $page;
            }
        }

        if ($start !== null) {
            $ranges[] = $start === $previous ? "{$start}" : "{$start}-{$previous}";
        }

        return implode(',', $ranges);
    }
}
