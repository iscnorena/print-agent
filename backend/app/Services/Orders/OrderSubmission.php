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
     * PDF is one job, printed whole as the customer chose: all in color or all in
     * black and white. Pages without color only cost less.
     */
    public function confirm(Order $order): Order
    {
        $order->loadMissing(['files', 'business', 'location', 'customer']);
        $quote = $this->pricer->quote($order);
        DB::transaction(function () use ($order, $quote): void {
            foreach ($this->pricer->printables($order) as $printable) {
                $copies = $printable->copiesFor((int) $order->copies);
                $amount = array_sum(array_map(
                    fn (float $area): float => $this->pricer->price($order, PageClass::of($area, (bool) $order->color), $printable),
                    $printable->areas,
                ));

                $this->jobs->submitForOrder(
                    $order,
                    $printable->path,
                    $printable->name,
                    $printable->pages(),
                    (bool) $order->color,
                    round($amount * $copies, 2),
                    $printable->pageSize,
                    $copies,
                )->update(['page_color_areas' => $printable->areas]);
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
