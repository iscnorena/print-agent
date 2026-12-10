<?php

namespace App\Http\Controllers\Operator;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\WasteReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * "Merma": what the counter reprinted at no charge, by period.
 */
class WasteController extends Controller
{
    public const PERIODS = [
        'week' => 'Esta semana',
        'month' => 'Este mes',
        'last-month' => 'Mes pasado',
        'range' => 'Otras fechas',
    ];

    public function index(Request $request, Business $business, WasteReport $report): View
    {
        [$period, $from, $to] = self::period($request);

        return view('operator.waste.index', [
            'business' => $business,
            'period' => $period,
            'periods' => self::PERIODS,
            'from' => $from,
            'to' => $to,
            ...$report->for($business, $from, $to),
        ]);
    }

    /**
     * The chosen period in the shop's time zone, as [name, first moment, last moment].
     * Dates that do not make sense fall back to this month.
     *
     * @return array{string, CarbonImmutable, CarbonImmutable}
     */
    public static function period(Request $request, string $default = 'month'): array
    {
        $now = CarbonImmutable::now(config('printing.display_timezone'));
        $period = (string) $request->query('period', $default);

        if ($period === 'range') {
            try {
                $from = CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query('from'), $now->timezone);
                $to = CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query('to'), $now->timezone);
                if ($from && $to && $from <= $to) {
                    return ['range', $from->startOfDay(), $to->endOfDay()];
                }
            } catch (Throwable) {
                // Falls back to this month below.
            }
        }

        return match ($period) {
            'week' => ['week', $now->startOfWeek(), $now->endOfDay()],
            'last-month' => ['last-month', $now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            'last-week' => ['last-week', $now->subWeek()->startOfWeek(), $now->subWeek()->endOfWeek()],
            default => ['month', $now->startOfMonth(), $now->endOfDay()],
        };
    }
}
