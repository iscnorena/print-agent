{{-- Printers that cannot print right now; the page beeps when a new one appears. --}}
@foreach ($printers as $printer)
    @if ($problem = \App\Services\Alerts\PrinterWatch::problem($printer))
        <div class="alert alert-error printer-alert" role="alert" data-alert-key="{{ $printer->id }}:{{ $problem->value }}">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink: 0;"><path d="M12 3 2 20h20z"/><path d="M12 10v4"/><path d="M12 17h.01"/></svg>
            <div>
                <strong>{{ $problem->message($printer->name, $printer->printer_detail) }}</strong>
                @if (($waiting = $printer->printJobs()->whereIn('status', ['queued', 'printing'])->count()) > 0)
                    <div style="font-weight: 600;">{{ $waiting === 1 ? 'Hay 1 trabajo esperando en la impresora.' : "Hay {$waiting} trabajos esperando en la impresora." }}</div>
                @endif
            </div>
        </div>
    @endif
@endforeach
