<?php

namespace App\Services;

use App\Enums\CustomerStanding;
use App\Enums\PageClass;
use App\Enums\Paper;
use App\Enums\PaperSize;
use App\Enums\PrintJobStatus;
use App\Enums\QrSource;
use App\Models\BankImage;
use App\Models\BankImageUse;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerSearch;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\QrArrival;
use App\Models\QrScan;
use App\Services\Customers\CustomerStandings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a shop printed and charged in a period, who printed the most, black and
 * white against color, what customers look for and the orders nobody picked up.
 * Printed means sent to the printer (charged at the counter); reprints are waste, not sales.
 */
class SalesReport
{
    private const TOP = 10;

    public function __construct(private CustomerStandings $standings) {}

    /**
     * @return array{
     *     orders: int,
     *     sheets: int,
     *     charged: float,
     *     bw: array{pages: int, money: float},
     *     color: array{pages: int, money: float},
     *     customers: list<array{customer: Customer, orders: int, sheets: int, charged: float, standing: array{standing: CustomerStanding, pickedUp: int, leftBehind: int}|null}>,
     *     imageSearches: list<array{name: string, count: int}>,
     *     topicSearches: list<array{name: string, count: int}>,
     *     puzzleSearches: list<array{name: string, count: int}>,
     *     chosenImages: list<array{image: BankImage, count: int}>,
     *     qr: list<array{source: QrSource, scans: int, wrote: int, new: int, orders: int, charged: float}>,
     *     leftBehind: list<array{customer: ?Customer, folio: string, value: float, at: CarbonInterface}>,
     *     leftBehindValue: float,
     * }
     */
    public function for(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $between = [$from->utc(), $to->utc()];
        $ofBusiness = fn (Builder $query) => $query->whereHas('location', fn (Builder $location) => $location->where('business_id', $business->id));

        $printed = $ofBusiness(PrintJob::query())
            ->whereNull('reprint_of_id')
            ->whereNotNull('queued_at')
            ->where('status', '!=', PrintJobStatus::Cancelled)
            ->whereBetween('queued_at', $between)
            ->with(['location.business', 'order', 'customer'])
            ->get();

        $ink = ['bw' => ['pages' => 0, 'money' => 0.0], 'color' => ['pages' => 0, 'money' => 0.0]];
        foreach ($printed as $job) {
            foreach (self::pages($job, $business) as [$inColor, $copies, $money]) {
                $ink[$inColor ? 'color' : 'bw']['pages'] += $copies;
                $ink[$inColor ? 'color' : 'bw']['money'] += $money;
            }
        }

        $units = $printed->groupBy(fn (PrintJob $job): string => self::unit($job));
        $charged = $units->map(fn (Collection $jobs): float => self::charged($jobs));

        $byCustomer = $units
            ->filter(fn (Collection $jobs): bool => $jobs->first()->customer !== null)
            ->groupBy(fn (Collection $jobs): int => $jobs->first()->customer_id, preserveKeys: true)
            ->map(fn (Collection $customerUnits): array => [
                'customer' => $customerUnits->first()->first()->customer,
                'orders' => $customerUnits->count(),
                'sheets' => (int) $customerUnits->flatten(1)->sum(fn (PrintJob $job): int => $job->sheets()),
                'charged' => round((float) $customerUnits->keys()->sum(fn (string $unit): float => $charged[$unit]), 2),
            ])
            ->sortByDesc('sheets')
            ->take(self::TOP)
            ->values();
        $standings = $this->standings->for($byCustomer->pluck('customer.id'));

        return [
            'orders' => $units->count(),
            'sheets' => (int) $printed->sum(fn (PrintJob $job): int => $job->sheets()),
            'charged' => round((float) $charged->sum(), 2),
            'bw' => ['pages' => $ink['bw']['pages'], 'money' => round($ink['bw']['money'], 2)],
            'color' => ['pages' => $ink['color']['pages'], 'money' => round($ink['color']['money'], 2)],
            'customers' => $byCustomer->map(fn (array $row): array => [...$row, 'standing' => $standings[$row['customer']->id] ?? null])->all(),
            'imageSearches' => self::searches($business, CustomerSearch::IMAGE, $between),
            'topicSearches' => self::searches($business, CustomerSearch::TOPIC, $between),
            'puzzleSearches' => self::searches($business, [CustomerSearch::WORD_SEARCH, CustomerSearch::CROSSWORD], $between),
            'chosenImages' => self::chosenImages($business, $between),
            'qr' => self::qr($business, $between, $units, $charged),
            ...self::leftBehind($ofBusiness(PrintJob::query()), $between),
        ];
    }

    /**
     * Each printed page of a job as [in color, copies, what it was worth].
     *
     * @return list<array{bool, int, float}>
     */
    private static function pages(PrintJob $job, Business $business): array
    {
        $copies = max(1, (int) $job->copies);
        $oficio = $job->page_size === PaperSize::Oficio && $job->paper === Paper::Oficio;
        $pages = [];
        foreach ($job->printedPages() as $page) {
            $class = $job->page_color_areas !== null
                ? PageClass::of((float) ($job->page_color_areas[$page - 1] ?? 0), (bool) $job->color)
                : ($job->color ? PageClass::ColorHalf : PageClass::Gray);
            $pages[] = [(bool) $job->color, $copies, $business->pagePrice($class, $oficio) * $copies];
        }

        return $pages;
    }

    /**
     * A WhatsApp order counts once however many files it has; a web upload on its own.
     */
    private static function unit(PrintJob $job): string
    {
        return $job->order_id !== null ? "o{$job->order_id}" : "j{$job->id}";
    }

    /**
     * What the counter charged for an order (its adjusted total if it changed) or a single job.
     *
     * @param  Collection<int, PrintJob>  $jobs
     */
    private static function charged(Collection $jobs): float
    {
        $order = $jobs->first()->order;
        if ($order !== null) {
            return (float) ($order->charged_total ?? $order->total ?? 0);
        }

        return (float) $jobs->sum(fn (PrintJob $job): float => (float) ($job->price ?? $job->quote() ?? 0));
    }

    /**
     * The most asked-for searches, written the same way or not ("Benito Juárez", "benito juarez").
     *
     * @param  string|list<string>  $kinds
     * @param  array{CarbonImmutable, CarbonImmutable}  $between
     * @return list<array{name: string, count: int}>
     */
    private static function searches(Business $business, string|array $kinds, array $between): array
    {
        return CustomerSearch::query()
            ->where('business_id', $business->id)
            ->whereIn('kind', (array) $kinds)
            ->whereBetween('created_at', $between)
            ->pluck('query')
            ->groupBy(fn (string $query): string => Str::of($query)->lower()->ascii()->squish()->toString())
            ->map(fn (Collection $same): array => [
                'name' => (string) $same->countBy()->sortDesc()->keys()->first(),
                'count' => $same->count(),
            ])
            ->sortByDesc('count')
            ->take(self::TOP)
            ->values()
            ->all();
    }

    /**
     * @param  array{CarbonImmutable, CarbonImmutable}  $between
     * @return list<array{image: BankImage, count: int}>
     */
    private static function chosenImages(Business $business, array $between): array
    {
        $counts = BankImageUse::query()
            ->where('business_id', $business->id)
            ->whereBetween('created_at', $between)
            ->pluck('bank_image_id')
            ->countBy()
            ->sortDesc()
            ->take(8);
        $images = BankImage::query()->whereIn('id', $counts->keys())->get()->keyBy('id');

        return $counts
            ->filter(fn (int $count, int $id): bool => $images->has($id))
            ->map(fn (int $count, int $id): array => ['image' => $images[$id], 'count' => $count])
            ->values()
            ->all();
    }

    /**
     * What each printed QR brought in: times opened, customers who wrote, how many had
     * never written, and the orders charged in the period that they started within a few
     * days of arriving (each order goes to the last QR the customer came from).
     *
     * @param  array{CarbonImmutable, CarbonImmutable}  $between
     * @param  Collection<string, Collection<int, PrintJob>>  $units
     * @param  Collection<string, float>  $charged
     * @return list<array{source: QrSource, scans: int, wrote: int, new: int, orders: int, charged: float}>
     */
    private static function qr(Business $business, array $between, Collection $units, Collection $charged): array
    {
        $scans = QrScan::query()->where('business_id', $business->id)->whereBetween('created_at', $between)
            ->toBase()->selectRaw('source, count(*) as total')->groupBy('source')->pluck('total', 'source');
        $arrivals = QrArrival::query()->where('business_id', $business->id)->whereBetween('created_at', $between)->get()
            ->groupBy(fn (QrArrival $arrival): string => $arrival->source->value);

        $orders = $units->filter(fn (Collection $jobs): bool => $jobs->first()->order !== null)
            ->map(fn (Collection $jobs): Order => $jobs->first()->order);
        $history = QrArrival::query()->where('business_id', $business->id)
            ->whereIn('customer_id', $orders->pluck('customer_id')->unique())
            ->oldest()->orderBy('id')->get()->groupBy('customer_id');
        $cameFrom = function (Order $order) use ($history): string {
            $last = $history->get($order->customer_id, collect())->last(
                fn (QrArrival $arrival): bool => $arrival->created_at->betweenIncluded($order->created_at->copy()->subDays(QrArrival::ORDER_DAYS), $order->created_at),
            );

            return $last?->source->value ?? '';
        };
        $bySource = $orders->groupBy($cameFrom, preserveKeys: true);

        return array_map(function (QrSource $source) use ($scans, $arrivals, $bySource, $charged): array {
            $came = $arrivals->get($source->value, collect());
            $ordered = $bySource->get($source->value, collect());

            return [
                'source' => $source,
                'scans' => (int) ($scans[$source->value] ?? 0),
                'wrote' => $came->unique('customer_id')->count(),
                'new' => $came->where('is_new_customer', true)->unique('customer_id')->count(),
                'orders' => $ordered->count(),
                'charged' => round((float) $ordered->keys()->sum(fn (string $unit): float => $charged[$unit]), 2),
            ];
        }, QrSource::cases());
    }

    /**
     * Orders that expired waiting for the customer in the period, and what they were worth.
     *
     * @param  Builder<PrintJob>  $jobs
     * @param  array{CarbonImmutable, CarbonImmutable}  $between
     * @return array{leftBehind: list<array{customer: ?Customer, folio: string, value: float, at: CarbonInterface}>, leftBehindValue: float}
     */
    private static function leftBehind(Builder $jobs, array $between): array
    {
        $rows = $jobs
            ->whereNull('reprint_of_id')
            ->where('status', PrintJobStatus::Expired)
            ->whereBetween('updated_at', $between)
            ->with(['location.business', 'order', 'customer'])
            ->get()
            ->groupBy(fn (PrintJob $job): string => self::unit($job))
            ->map(fn (Collection $unit): array => [
                'customer' => $unit->first()->customer,
                'folio' => (string) ($unit->first()->order->folio ?? $unit->first()->folio),
                'value' => round(self::charged($unit), 2),
                'at' => $unit->first()->updated_at,
            ])
            ->sortByDesc('at')
            ->values();

        return ['leftBehind' => $rows->all(), 'leftBehindValue' => round((float) $rows->sum('value'), 2)];
    }
}
