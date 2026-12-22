@extends('layouts.app')

@section('title', 'Caja')

@section('header')
    @include('partials.staff-header', ['active' => 'cash'])
@endsection

@push('styles')
    <style>
        .cash-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; }
        .cash-periods { display: flex; flex-wrap: wrap; gap: 6px; }
        .cash-periods a { display: inline-flex; align-items: center; min-height: 40px; padding: 0 14px; border: 1px solid var(--line); border-radius: 999px; color: var(--ink-2); text-decoration: none; font-weight: 600; font-size: 15px; }
        .cash-periods a[aria-current] { border-color: var(--accent); background: var(--accent-soft); color: var(--accent-ink); }
        .cash-range { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; }
        .cash-range .field { gap: 4px; }
        .cash-figures { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); padding: 0; overflow: hidden; }
        .cash-figure { display: flex; flex-direction: column; gap: 4px; padding: 18px 20px; }
        .cash-figure + .cash-figure { border-left: 1px solid var(--line); }
        .cash-figure strong { font-size: 30px; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1.1; }
        .cash-figure span { color: var(--muted); font-size: 14px; }
        .cash-figure.is-short strong { color: var(--error); }
        .cash-figure.is-over strong { color: var(--warn); }

        /* Each shift is a register ticket: the arithmetic of the close, then its result. */
        .tickets { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 18px; align-items: start; }
        .ticket { position: relative; display: flex; flex-direction: column; background: var(--surface); border: 1px solid var(--line); border-top: 5px solid var(--status, var(--line)); border-radius: 6px 6px 0 0; padding: 16px 18px 26px; }
        .ticket::after { content: ""; position: absolute; left: -1px; right: -1px; bottom: -9px; height: 10px; background: radial-gradient(circle at 6px -1px, transparent 6px, var(--surface) 6.5px) 0 0 / 12px 10px repeat-x; filter: drop-shadow(0 1px 0 var(--line)); }
        .ticket.is-even { --status: var(--ok); }
        .ticket.is-short, .ticket.is-unclosed { --status: var(--error); }
        .ticket.is-over { --status: var(--warn); }
        .ticket.is-open { --status: var(--accent); }
        .ticket-who { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; }
        .ticket-who h3 { font-size: 17px; overflow-wrap: anywhere; }
        .ticket-when { color: var(--muted); font-size: 13px; font-weight: 600; margin-top: 2px; }
        .ticket-lines { display: flex; flex-direction: column; gap: 5px; margin: 14px 0 0; padding: 0; list-style: none; font-size: 15px; }
        .ticket-lines li { display: flex; justify-content: space-between; gap: 12px; }
        .ticket-lines li span:first-child { color: var(--ink-2); overflow-wrap: anywhere; }
        .ticket-lines li span:last-child, .ticket-entries span:last-child { font-variant-numeric: tabular-nums; font-weight: 700; white-space: nowrap; }
        .ticket-lines .rule { border-top: 1px dashed var(--field); margin: 6px 0 2px; }
        .ticket-lines .strong span { font-weight: 800; color: var(--ink); }
        .ticket-result { margin-top: 14px; padding: 10px 12px; border-radius: 8px; font-weight: 800; font-size: 16px; text-align: center; background: var(--subtle); color: var(--ink-2); }
        .is-even .ticket-result { background: var(--ok-bg); color: var(--ok); }
        .is-short .ticket-result, .is-unclosed .ticket-result { background: var(--error-bg); color: var(--error); }
        .is-over .ticket-result { background: var(--warn-bg); color: var(--warn); }
        .is-open .ticket-result { background: var(--accent-soft); color: var(--accent-ink); }
        .ticket-result small { display: block; font-size: 13px; font-weight: 600; margin-top: 2px; }
        .ticket details { margin-top: 12px; font-size: 14px; }
        .ticket summary { cursor: pointer; font-weight: 700; color: var(--ink-2); min-height: 32px; display: flex; align-items: center; }
        .ticket-entries { display: flex; flex-direction: column; gap: 4px; margin: 6px 0 0; padding: 0; list-style: none; }
        .ticket-entries li { display: grid; grid-template-columns: 62px minmax(0, 1fr) auto; gap: 8px; }
        .ticket-entries time { color: var(--muted); font-variant-numeric: tabular-nums; }
        .ticket-entries .voided { color: var(--muted); text-decoration: line-through; }

        .cashiers { display: flex; flex-direction: column; gap: 0; }
        .cashier { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; padding: 12px 0; border-top: 1px solid var(--line-soft); }
        .cashier:first-child { border-top: 0; padding-top: 0; }
        .cashier-actions { display: flex; align-items: center; gap: 4px; }
        .cashier-form { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto; align-items: end; gap: 12px; width: 100%; }
        .cashier-form .field { gap: 6px; }
        .cashier-commands { margin: 0; padding-left: 18px; color: var(--ink-2); font-size: 14px; display: flex; flex-direction: column; gap: 3px; }
        .cashier-commands code { font: inherit; font-weight: 700; color: var(--ink); }
        @media (max-width: 640px) {
            .cash-figures { grid-template-columns: 1fr 1fr; }
            .cash-figure:first-child { grid-column: 1 / -1; border-bottom: 1px solid var(--line); }
            .cash-figure:nth-child(2) { border-left: 0; }
            .cashier-form { grid-template-columns: 1fr; }
        }
    </style>
@endpush

@section('content')
    @php
        $money = fn (float $amount): string => \App\Services\Orders\OrderQuote::money($amount);
        $time = fn ($at): string => \App\Services\Cash\CashRegister::time($at);
    @endphp
    <main class="container stack" style="gap: 24px;">
        @if (session('status'))
            <div class="alert alert-ok" role="status">{{ session('status') }}</div>
        @endif

        <div class="cash-head">
            <div class="stack" style="gap: 4px;">
                <h1 style="font-size: 26px;">Caja</h1>
                <p class="muted">
                    Lo que tus cajeras mandaron al bot,
                    {{ $period === 'today' ? 'hoy' : 'del '.$from->translatedFormat('j \d\e F').' al '.$to->translatedFormat('j \d\e F \d\e Y') }}.
                </p>
            </div>
            <nav class="cash-periods" aria-label="Periodo">
                @foreach ($periods as $key => $label)
                    @continue($key === 'range')
                    <a href="{{ route('operator.print-jobs.cash', ['period' => $key]) }}" @if ($period === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
        </div>

        <form class="cash-range" method="GET" action="{{ route('operator.print-jobs.cash') }}">
            <input type="hidden" name="period" value="range">
            <div class="field">
                <label for="from" class="label">Desde</label>
                <input id="from" class="input" type="date" name="from" value="{{ $from->format('Y-m-d') }}" required>
            </div>
            <div class="field">
                <label for="to" class="label">Hasta</label>
                <input id="to" class="input" type="date" name="to" value="{{ $to->format('Y-m-d') }}" required>
            </div>
            <button type="submit" class="btn btn-outline">Ver esas fechas</button>
        </form>

        @if ($shifts->isEmpty())
            <div class="card" style="padding: 28px 24px;">
                <h2 style="font-size: 18px;">Sin turnos en este periodo</h2>
                <p class="muted" style="margin-top: 6px;">
                    @if ($cashiers->isEmpty())
                        Agrega abajo a tus cajeras con su WhatsApp. Ellas le escriben <b>abrir caja 250</b> al bot y desde ahí mandan cada venta.
                    @else
                        Cuando una cajera le escriba <b>abrir caja</b> al bot, su turno aparece aquí.
                    @endif
                </p>
            </div>
        @else
            <section class="card cash-figures" aria-label="Totales">
                <div class="cash-figure">
                    <strong>{{ $money($sales) }}</strong>
                    <span>de ventas en {{ $shifts->count() === 1 ? '1 turno' : $shifts->count().' turnos' }}</span>
                </div>
                <div class="cash-figure">
                    <strong>{{ $money($payments) }}</strong>
                    <span>de pagos sacados de la caja</span>
                </div>
                <div class="cash-figure {{ $difference < 0 ? 'is-short' : ($difference > 0 ? 'is-over' : '') }}">
                    <strong>{{ $difference < 0 ? '−'.$money(-$difference) : ($difference > 0 ? '+'.$money($difference) : $money(0)) }}</strong>
                    <span>{{ $difference < 0 ? 'faltante' : ($difference > 0 ? 'sobrante' : 'de diferencia') }}{{ $withoutCount > 0 ? ' · '.($withoutCount === 1 ? '1 turno sin corte' : "{$withoutCount} turnos sin corte") : '' }}</span>
                </div>
            </section>

            <section class="tickets" aria-label="Turnos">
                @foreach ($shifts as $shift)
                    @php
                        $difference = $shift->difference();
                        $state = match (true) {
                            $shift->isOpen() => 'open',
                            $shift->closed_without_count => 'unclosed',
                            $difference < 0 => 'short',
                            $difference > 0 => 'over',
                            default => 'even',
                        };
                        $sales = $shift->counting(\App\Enums\CashEntryKind::Sale);
                        $local = \App\Services\Cash\CashRegister::local($shift->opened_at);
                    @endphp
                    <article class="ticket is-{{ $state }}">
                        <div class="ticket-who">
                            <h3>{{ $shift->cashier_name }}</h3>
                            <span class="hint">{{ $local->translatedFormat('D j M') }}</span>
                        </div>
                        <p class="ticket-when">
                            {{ $time($shift->opened_at) }}
                            @if ($state === 'open') · abierta @elseif ($state === 'unclosed') · sin corte @else a {{ $time($shift->closed_at) }} @endif
                        </p>

                        <ul class="ticket-lines">
                            <li><span>Caja inicial</span><span>{{ $money($shift->opening_amount) }}</span></li>
                            <li><span>Ventas ({{ $sales->count() }})</span><span>{{ $money($shift->total(\App\Enums\CashEntryKind::Sale)) }}</span></li>
                            @foreach ($shift->counting(\App\Enums\CashEntryKind::Refund) as $refund)
                                <li><span>Devolución{{ $refund->note ? ' · '.$refund->note : '' }}</span><span>−{{ $money($refund->amount) }}</span></li>
                            @endforeach
                            @foreach ($shift->counting(\App\Enums\CashEntryKind::Payment) as $payment)
                                <li><span>Pago{{ $payment->note ? ' · '.$payment->note : '' }}</span><span>−{{ $money($payment->amount) }}</span></li>
                            @endforeach
                            <li class="rule" aria-hidden="true"></li>
                            <li class="strong"><span>{{ $state === 'open' ? 'Debe haber ahora' : 'Debía haber' }}</span><span>{{ $money($shift->expected()) }}</span></li>
                            @if ($shift->counted_amount !== null)
                                <li><span>Contado</span><span>{{ $money($shift->counted_amount) }}</span></li>
                            @endif
                        </ul>

                        <p class="ticket-result">
                            {{ match ($state) {
                                'open' => 'Turno abierto',
                                'unclosed' => 'Sin corte',
                                'short' => 'Faltan '.$money(-$difference),
                                'over' => 'Sobran '.$money($difference),
                                default => 'Cuadra exacto',
                            } }}
                            @if ($state === 'unclosed')
                                <small>El sistema lo cerró al terminar el día.</small>
                            @endif
                        </p>

                        @if ($shift->entries->isNotEmpty())
                            @php
                                $voided = $shift->entries->whereNotNull('voided_at')->count();
                            @endphp
                            <details>
                                <summary>Ver lo que mandó ({{ $shift->entries->count() }}){{ $voided > 0 ? " · {$voided} ".($voided === 1 ? 'borrada' : 'borradas') : '' }}</summary>
                                <ul class="ticket-entries">
                                    @foreach ($shift->entries as $entry)
                                        <li @class(['voided' => $entry->voided_at !== null])>
                                            <time datetime="{{ $entry->created_at->toIso8601String() }}">{{ $time($entry->created_at) }}</time>
                                            <span>{{ $entry->kind === \App\Enums\CashEntryKind::Sale ? ($entry->note ?? 'Venta') : $entry->kind->label().($entry->note ? ' · '.$entry->note : '') }}{{ $entry->voided_at ? ' (borrada)' : '' }}</span>
                                            <span>{{ $entry->kind === \App\Enums\CashEntryKind::Sale ? '' : '−' }}{{ $money($entry->amount) }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    </article>
                @endforeach
            </section>
        @endif

        @unless (auth()->user()->isCashier())
        <section class="card stack" style="gap: 16px;" aria-labelledby="cashiers-title">
            <div class="stack" style="gap: 4px;">
                <h2 id="cashiers-title" style="font-size: 18px;">Cajeras</h2>
                <p class="hint">Le escriben al bot de {{ $business->sender()->name }} desde su WhatsApp. El bot nunca les dice cuánto debe haber en la caja; el corte te llega por Telegram.</p>
            </div>

            @if ($cashiers->isNotEmpty())
                <div class="cashiers">
                    @foreach ($cashiers as $cashier)
                        @php
                            $bag = "cashier{$cashier->id}";
                        @endphp
                        <div class="cashier">
                            @if ($editing === $cashier->id || $errors->{$bag}->any())
                                <form class="cashier-form" method="POST" action="{{ route('operator.print-jobs.cash.cashiers.update', $cashier) }}">
                                    @csrf
                                    @method('PUT')
                                    <div class="field">
                                        <label for="name-{{ $cashier->id }}" class="label">Nombre</label>
                                        <input id="name-{{ $cashier->id }}" class="input" name="name" maxlength="60" value="{{ old('name', $cashier->name) }}" required>
                                        @error('name', $bag) <div class="error">{{ $message }}</div> @enderror
                                    </div>
                                    <div class="field">
                                        <label for="phone-{{ $cashier->id }}" class="label">WhatsApp</label>
                                        <input id="phone-{{ $cashier->id }}" class="input" name="phone" inputmode="tel" value="{{ old('phone', $cashier->phone) }}" required>
                                        @error('phone', $bag) <div class="error">{{ $message }}</div> @enderror
                                    </div>
                                    <div class="cashier-actions">
                                        <button type="submit" class="btn btn-dark">Guardar</button>
                                        <a class="link-btn" href="{{ route('operator.print-jobs.cash', ['period' => $period]) }}">Cancelar</a>
                                    </div>
                                </form>
                            @else
                                <div>
                                    <b>{{ $cashier->name }}</b>
                                    <span class="muted" style="margin-left: 8px;">{{ $cashier->formattedPhone() }}</span>
                                </div>
                                <div class="cashier-actions">
                                    <a class="link-btn" href="{{ route('operator.print-jobs.cash', ['period' => $period, 'edit' => $cashier->id]) }}">Editar</a>
                                    <form method="POST" action="{{ route('operator.print-jobs.cash.cashiers.destroy', $cashier) }}" onsubmit="return confirm('¿Quitar a {{ $cashier->name }}? Ya no podrá mandar ventas; sus turnos se quedan en la lista.')">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="link-btn">Quitar</button>
                                    </form>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            <form class="cashier-form" method="POST" action="{{ route('operator.print-jobs.cash.cashiers.store', ['period' => $period]) }}" style="padding-top: 14px; border-top: 1px solid var(--line-soft);" data-once>
                @csrf
                <div class="field">
                    <label for="cashier-name" class="label">Nombre</label>
                    <input id="cashier-name" class="input" name="name" maxlength="60" value="{{ old('name') }}" required>
                    @error('name', 'cashier') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="cashier-phone" class="label">WhatsApp</label>
                    <input id="cashier-phone" class="input" name="phone" inputmode="tel" placeholder="744 123 4567" value="{{ old('phone') }}" required>
                    @error('phone', 'cashier') <div class="error">{{ $message }}</div> @enderror
                </div>
                <button type="submit" class="btn btn-dark">Agregar cajera</button>
            </form>

            <div class="stack" style="gap: 6px;">
                <p class="label">Lo que ellas escriben al bot</p>
                <ul class="cashier-commands">
                    <li><code>abrir caja 250</code> al empezar el turno</li>
                    <li><code>23</code> o <code>150 engargolado</code> por cada venta</li>
                    <li><code>borrar</code> para quitar la última venta</li>
                    <li><code>pago 80 bolsas</code> por lo que sacan de la caja, y <code>devolución 30</code></li>
                    <li><code>corte</code> al terminar, y luego solo lo que hay en la caja: <code>350</code></li>
                    <li><code>corregir</code> si se equivocó al poner cuánto había</li>
                </ul>
            </div>
        </section>
        @endunless
    </main>
@endsection
