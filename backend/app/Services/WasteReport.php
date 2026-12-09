<?php

namespace App\Services;

use App\Enums\PrintJobStatus;
use App\Models\Business;
use App\Models\PrintJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What the counter printed again at no charge (jams, smudged sheets…) in a
 * period: sheets, what they would have cost the customer, and why.
 */
class WasteReport
{
    /**
     * @return array{
     *     reprints: Collection<int, array{job: PrintJob, sheets: int, cost: float}>,
     *     count: int,
     *     sheets: int,
     *     cost: float,
     *     byReason: list<array{name: string, count: int, sheets: int, cost: float}>,
     *     byPrinter: list<array{name: string, count: int, sheets: int, cost: float}>,
     *     byOperator: list<array{name: string, count: int, sheets: int, cost: float}>,
     * }
     */
    public function for(Business $business, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $reprints = PrintJob::query()
            ->whereNotNull('reprint_of_id')
            ->whereHas('location', fn ($query) => $query->where('business_id', $business->id))
            ->where('status', '!=', PrintJobStatus::Cancelled)
            ->whereBetween('created_at', [$from->utc(), $to->utc()])
            ->with(['location.business', 'printer', 'reprintedBy', 'reprintOf.order'])
            ->latest('id')
            ->get()
            ->map(fn (PrintJob $job): array => [
                'job' => $job,
                'sheets' => $job->sheets(),
                'cost' => (float) ($job->quote() ?? 0),
            ]);

        return [
            'reprints' => $reprints,
            'count' => $reprints->count(),
            'sheets' => (int) $reprints->sum('sheets'),
            'cost' => round((float) $reprints->sum('cost'), 2),
            'byReason' => self::group($reprints, fn (PrintJob $job): string => $job->reprint_reason?->label() ?? 'Sin motivo'),
            'byPrinter' => self::group($reprints, fn (PrintJob $job): string => $job->printer->name ?? 'Sin impresora'),
            'byOperator' => self::group($reprints, fn (PrintJob $job): string => $job->reprintedBy->name ?? 'Sin usuario'),
        ];
    }

    /**
     * @param  Collection<int, array{job: PrintJob, sheets: int, cost: float}>  $reprints
     * @param  callable(PrintJob): string  $key
     * @return list<array{name: string, count: int, sheets: int, cost: float}>
     */
    private static function group(Collection $reprints, callable $key): array
    {
        return $reprints
            ->groupBy(fn (array $row): string => $key($row['job']))
            ->map(fn (Collection $rows, string $name): array => [
                'name' => $name,
                'count' => $rows->count(),
                'sheets' => (int) $rows->sum('sheets'),
                'cost' => round((float) $rows->sum('cost'), 2),
            ])
            ->sortByDesc('sheets')
            ->values()
            ->all();
    }
}
