<?php

namespace App\Http\Controllers\Operator;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\SalesReport;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Reportes": what the shop printed and charged, who prints the most, black and
 * white against color, what customers look for and the orders left behind.
 */
class ReportController extends Controller
{
    public const PERIODS = [
        'week' => 'Esta semana',
        'last-week' => 'Semana pasada',
        'month' => 'Este mes',
        'last-month' => 'Mes pasado',
        'range' => 'Otras fechas',
    ];

    public function index(Request $request, Business $business, SalesReport $report): View
    {
        [$period, $from, $to] = WasteController::period($request, 'week');

        return view('operator.reports.index', [
            'business' => $business,
            'period' => $period,
            'periods' => self::PERIODS,
            'from' => $from,
            'to' => $to,
            ...$report->for($business, $from, $to),
        ]);
    }
}
