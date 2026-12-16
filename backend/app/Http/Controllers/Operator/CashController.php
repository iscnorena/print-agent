<?php

namespace App\Http\Controllers\Operator;

use App\Enums\CashEntryKind;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Cashier;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "Caja": the shifts the cashiers sent through the bot, and who the cashiers are.
 */
class CashController extends Controller
{
    public const PERIODS = [
        'today' => 'Hoy',
        'week' => 'Esta semana',
        'month' => 'Este mes',
        'last-month' => 'Mes pasado',
        'range' => 'Otras fechas',
    ];

    public function index(Request $request, Business $business): View
    {
        if ($request->query('period', 'today') === 'today') {
            $now = CarbonImmutable::now(config('printing.display_timezone'));
            [$period, $from, $to] = ['today', $now->startOfDay(), $now->endOfDay()];
        } else {
            [$period, $from, $to] = WasteController::period($request);
        }

        $shifts = $business->cashShifts()
            ->with('entries')
            ->whereBetween('opened_at', [$from->utc(), $to->utc()])
            ->orderByDesc('opened_at')
            ->get();
        $closed = $shifts->filter(fn ($shift) => $shift->difference() !== null);

        return view('operator.cash.index', [
            'business' => $business,
            'period' => $period,
            'periods' => self::PERIODS,
            'from' => $from,
            'to' => $to,
            'shifts' => $shifts,
            'sales' => $shifts->sum(fn ($shift) => $shift->netSales()),
            'payments' => $shifts->sum(fn ($shift) => $shift->total(CashEntryKind::Payment)),
            'difference' => $closed->sum(fn ($shift) => $shift->difference()),
            'withoutCount' => $shifts->where('closed_without_count', true)->count(),
            'cashiers' => $business->cashiers,
            'editing' => $request->integer('edit') ?: null,
        ]);
    }

    public function store(Request $request, Business $business): RedirectResponse
    {
        $business->cashiers()->create(self::validated($request));

        return redirect()->route('operator.print-jobs.cash', ['period' => $request->query('period')])->with('status', 'Cajera agregada. Ya puede escribirle al bot desde su WhatsApp.');
    }

    public function update(Request $request, Business $business, Cashier $cashier): RedirectResponse
    {
        abort_unless($cashier->business_id === $business->id, 404);
        $cashier->update(self::validated($request, $cashier));

        return redirect()->route('operator.print-jobs.cash')->with('status', 'Cajera guardada.');
    }

    public function destroy(Business $business, Cashier $cashier): RedirectResponse
    {
        abort_unless($cashier->business_id === $business->id, 404);
        // Her shifts stay in the reports, with her name.
        $cashier->shifts()->whereNull('closed_at')->update(['closed_at' => now(), 'closed_without_count' => true]);
        $cashier->delete();

        return redirect()->route('operator.print-jobs.cash')->with('status', "Quitaste a {$cashier->name}. Sus turnos se quedan en la lista.");
    }

    /**
     * @return array{name: string, phone: string}
     */
    private static function validated(Request $request, ?Cashier $cashier = null): array
    {
        $request->merge(['phone' => Customer::normalizePhone((string) $request->input('phone')) ?? $request->input('phone')]);
        $bag = $cashier === null ? 'cashier' : "cashier{$cashier->id}";

        try {
            return $request->validate([
                'name' => ['required', 'string', 'max:60'],
                'phone' => ['required', 'digits:10', Rule::unique('cashiers', 'phone')->ignore($cashier?->id)],
            ], [
                'name.required' => 'Escribe su nombre.',
                'name.max' => 'El nombre es muy largo.',
                'phone.required' => 'Escribe su WhatsApp.',
                'phone.digits' => 'Escribe su WhatsApp a 10 dígitos, por ejemplo 744 123 4567.',
                'phone.unique' => 'Ese número ya es cajera de una papelería.',
            ]);
        } catch (ValidationException $e) {
            throw $e->errorBag($bag);
        }
    }
}
