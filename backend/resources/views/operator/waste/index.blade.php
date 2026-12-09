@extends('layouts.app')

@section('title', 'Merma')

@section('header')
    @include('partials.staff-header', ['active' => 'waste'])
@endsection

@push('styles')
    <style>
        .waste-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; }
        .waste-periods { display: flex; flex-wrap: wrap; gap: 6px; }
        .waste-periods a { display: inline-flex; align-items: center; min-height: 40px; padding: 0 14px; border: 1px solid var(--line); border-radius: 999px; color: var(--ink-2); text-decoration: none; font-weight: 600; font-size: 15px; }
        .waste-periods a[aria-current] { border-color: var(--accent); background: var(--accent-soft); color: var(--accent-ink); }
        .waste-range { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; }
        .waste-range .field { gap: 4px; }
        .waste-figures { display: grid; grid-template-columns: 2fr 1fr 1fr; gap: 0; padding: 0; overflow: hidden; }
        .waste-figure { display: flex; flex-direction: column; gap: 4px; padding: 18px 20px; }
        .waste-figure + .waste-figure { border-left: 1px solid var(--line); }
        .waste-figure strong { font-size: 30px; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1.1; }
        .waste-figure:first-child strong { font-size: 44px; }
        .waste-figure span { color: var(--muted); font-size: 14px; }
        .waste-groups { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; }
        .waste-group { display: flex; flex-direction: column; gap: 12px; padding: 16px 18px; }
        .waste-group h2 { font-size: 16px; }
        .waste-bar { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 4px 12px; font-size: 15px; }
        .waste-bar span:first-child { overflow-wrap: anywhere; }
        .waste-bar span:nth-child(2) { font-variant-numeric: tabular-nums; font-weight: 700; text-align: right; }
        .waste-bar i { grid-column: 1 / -1; display: block; height: 6px; border-radius: 3px; background: var(--accent); min-width: 3px; }
        .waste-bar small { grid-column: 1 / -1; color: var(--muted); font-size: 13px; margin-top: -2px; }
        .num { font-variant-numeric: tabular-nums; }
        @media (max-width: 860px) {
            .waste-groups { grid-template-columns: 1fr; }
        }
        @media (max-width: 560px) {
            .waste-figures { grid-template-columns: 1fr 1fr; }
            .waste-figure:first-child { grid-column: 1 / -1; border-bottom: 1px solid var(--line); }
            .waste-figure:nth-child(2) { border-left: 0; }
        }
    </style>
@endpush

@section('content')
    @php($money = fn (float $amount): string => \App\Services\Orders\OrderQuote::money($amount))
    @php($timezone = config('printing.display_timezone'))
    <main class="container stack" style="gap: 24px;">
        <div class="waste-head">
            <div class="stack" style="gap: 4px;">
                <h1 style="font-size: 26px;">Merma</h1>
                <p class="muted">Lo que se reimprimió sin cobrar, del {{ $from->translatedFormat('j \d\e F') }} al {{ $to->translatedFormat('j \d\e F \d\e Y') }}.</p>
            </div>
            <nav class="waste-periods" aria-label="Periodo">
                @foreach ($periods as $key => $label)
                    @continue($key === 'rango')
                    <a href="{{ route('operator.print-jobs.waste', ['periodo' => $key]) }}" @if ($period === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
        </div>

        <form class="waste-range" method="GET" action="{{ route('operator.print-jobs.waste') }}">
            <input type="hidden" name="periodo" value="rango">
            <div class="field">
                <label for="desde" class="label">Desde</label>
                <input id="desde" class="input" type="date" name="desde" value="{{ $from->format('Y-m-d') }}" required>
            </div>
            <div class="field">
                <label for="hasta" class="label">Hasta</label>
                <input id="hasta" class="input" type="date" name="hasta" value="{{ $to->format('Y-m-d') }}" required>
            </div>
            <button type="submit" class="btn btn-outline">Ver esas fechas</button>
        </form>

        @if ($count === 0)
            <div class="card" style="padding: 28px 24px;">
                <h2 style="font-size: 18px;">Sin reimpresiones en este periodo</h2>
                <p class="muted" style="margin-top: 6px;">Cada vez que alguien da <b>Reimprimir</b> en el mostrador, aquí se suman las hojas y el motivo.</p>
            </div>
        @else
            <section class="card waste-figures" aria-label="Totales">
                <div class="waste-figure">
                    <strong>{{ number_format($sheets) }}</strong>
                    <span>{{ $sheets === 1 ? 'hoja reimpresa' : 'hojas reimpresas' }}</span>
                </div>
                <div class="waste-figure">
                    <strong>{{ $money($cost) }}</strong>
                    <span>a precio de venta</span>
                </div>
                <div class="waste-figure">
                    <strong>{{ $count }}</strong>
                    <span>{{ $count === 1 ? 'reimpresión' : 'reimpresiones' }}</span>
                </div>
            </section>

            <div class="waste-groups">
                @foreach (['Por motivo' => $byReason, 'Por impresora' => $byPrinter, 'Por quién reimprimió' => $byOperator] as $title => $groups)
                    <section class="card waste-group">
                        <h2>{{ $title }}</h2>
                        @foreach ($groups as $group)
                            <div class="waste-bar">
                                <span>{{ $group['name'] }}</span>
                                <span>{{ $group['sheets'] }} {{ $group['sheets'] === 1 ? 'hoja' : 'hojas' }}</span>
                                <i style="width: {{ $sheets > 0 ? round($group['sheets'] / $sheets * 100, 1) : 0 }}%;" aria-hidden="true"></i>
                                <small>{{ $group['count'] }} {{ $group['count'] === 1 ? 'vez' : 'veces' }} · {{ $money($group['cost']) }}</small>
                            </div>
                        @endforeach
                    </section>
                @endforeach
            </div>

            <section class="stack" style="gap: 10px;" aria-labelledby="detail-title">
                <h2 id="detail-title" style="font-size: 18px;">Cada reimpresión</h2>
                <div class="table-wrap">
                    <table style="min-width: 720px;">
                        <thead>
                            <tr>
                                <th>Fecha</th>
                                <th>Folio</th>
                                <th>Archivo</th>
                                <th>Motivo</th>
                                <th>Quién</th>
                                <th class="num">Hojas</th>
                                <th class="num">Valor</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($reprints as $row)
                                @php($job = $row['job'])
                                <tr>
                                    <td class="muted num" style="white-space: nowrap;">{{ $job->created_at->timezone($timezone)->format('d/m H:i') }}</td>
                                    <td class="num">#{{ $job->reprintOf?->order?->folio ?? $job->reprintOf?->folio ?? $job->reprint_of_id }}</td>
                                    <td style="color: var(--ink-2); word-break: break-word;">
                                        {{ $job->original_name }}
                                        <div class="hint">{{ $job->optionsSummary() }}@if ($job->printer) · {{ $job->printer->name }} @endif</div>
                                    </td>
                                    <td>{{ $job->reprint_reason?->label() }}</td>
                                    <td>{{ $job->reprintedBy?->name ?? '—' }}</td>
                                    <td class="num">{{ $row['sheets'] }}</td>
                                    <td class="num">{{ $money($row['cost']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </main>
@endsection
