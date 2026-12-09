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
        'semana' => 'Esta semana',
        'mes' => 'Este mes',
        'mes-pasado' => 'Mes pasado',
        'rango' => 'Otras fechas',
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
    public static function period(Request $request): array
    {
        $now = CarbonImmutable::now(config('printing.display_timezone'));
        $period = (string) $request->query('periodo', 'mes');

        if ($period === 'rango') {
            try {
                $from = CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query('desde'), $now->timezone);
                $to = CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query('hasta'), $now->timezone);
                if ($from && $to && $from <= $to) {
                    return ['rango', $from->startOfDay(), $to->endOfDay()];
                }
            } catch (Throwable) {
                // Falls back to this month below.
            }
        }

        return match ($period) {
            'semana' => ['semana', $now->startOfWeek(), $now->endOfDay()],
            'mes-pasado' => ['mes-pasado', $now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            default => ['mes', $now->startOfMonth(), $now->endOfDay()],
        };
    }
}
