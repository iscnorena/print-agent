@extends('layouts.app')

@section('title', 'Reportes')

@section('header')
    @include('partials.staff-header', ['active' => 'reports'])
@endsection

@push('styles')
    <style>
        .report-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; }
        .report-periods { display: flex; flex-wrap: wrap; gap: 6px; }
        .report-periods a { display: inline-flex; align-items: center; min-height: 40px; padding: 0 14px; border: 1px solid var(--line); border-radius: 999px; color: var(--ink-2); text-decoration: none; font-weight: 600; font-size: 15px; }
        .report-periods a[aria-current] { border-color: var(--accent); background: var(--accent-soft); color: var(--accent-ink); }
        .report-range { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; }
        .report-range .field { gap: 4px; }
        .num { font-variant-numeric: tabular-nums; }
        .rank th.num, .rank td.num, .money { text-align: right; }
        .rank td:first-child, .rank th:first-child { text-align: left; }

        .figures { display: grid; grid-template-columns: 2fr 1fr 1fr; padding: 0; overflow: hidden; }
        .figure { display: flex; flex-direction: column; gap: 4px; padding: 18px 20px; }
        .figure + .figure { border-left: 1px solid var(--line); }
        .figure strong { font-size: 30px; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1.1; }
        .figure:first-child strong { font-size: 44px; }
        .figure span { color: var(--muted); font-size: 14px; }

        /* Black and white against color: one strip, gray ink and the three color inks. */
        .ink { display: flex; flex-direction: column; gap: 14px; padding: 18px 20px; }
        .ink-strip { display: flex; height: 22px; border-radius: 6px; overflow: hidden; background: var(--track); }
        .ink-strip i { display: block; min-width: 4px; }
        .ink-strip .ink-bw { background: #3A404B; }
        .ink-strip .ink-color { background: linear-gradient(90deg, #00A3D9, #E5007E 55%, #FFD400); }
        .ink-legend { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .ink-legend div { display: flex; flex-direction: column; gap: 2px; }
        .ink-legend b { font-size: 22px; font-variant-numeric: tabular-nums; }
        .ink-legend span { color: var(--muted); font-size: 14px; }
        .ink-legend div:last-child { text-align: right; }
        .ink-swatch { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 6px; vertical-align: 0; }

        .report-grid { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: 16px; align-items: start; }
        .panel { display: flex; flex-direction: column; gap: 12px; padding: 16px 18px; }
        .panel h2 { font-size: 16px; }
        .panel .empty { color: var(--muted); font-size: 14px; }
        .who { display: flex; flex-direction: column; }
        .who b { font-weight: 700; }
        .who small { color: var(--muted); font-size: 13px; white-space: nowrap; }
        .who .standing { margin-left: 0; margin-top: 3px; align-self: flex-start; }
        .rank td:first-child { color: var(--muted); width: 1%; }

        .bar { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 4px 12px; font-size: 15px; }
        .bar span:first-child { overflow-wrap: anywhere; }
        .bar span:nth-child(2) { font-variant-numeric: tabular-nums; font-weight: 700; }
        .bar i { grid-column: 1 / -1; display: block; height: 6px; border-radius: 3px; background: var(--accent); min-width: 3px; }
        .searches { display: grid; grid-template-columns: 1fr; gap: 18px; }
        .searches h3 { font-size: 14px; color: var(--ink-2); margin-bottom: 8px; }
        .searches .stack { gap: 10px; }

        .chosen { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
        .chosen figure { margin: 0; display: flex; flex-direction: column; gap: 4px; }
        .chosen img { width: 100%; aspect-ratio: 1; object-fit: contain; background: var(--subtle); border: 1px solid var(--line-soft); border-radius: 8px; }
        .chosen figcaption { font-size: 12px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .chosen figcaption b { color: var(--ink); }

        @media (max-width: 860px) {
            .report-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 560px) {
            .figures { grid-template-columns: 1fr 1fr; }
            .figure:first-child { grid-column: 1 / -1; border-bottom: 1px solid var(--line); }
            .figure:nth-child(2) { border-left: 0; }
            .chosen { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .rank .orders { display: none; }
            /* Five figures do not fit in a row: each place with its figures under it. */
            .qr-table, .qr-table tbody { display: block; }
            .qr-table thead { display: none; }
            .qr-table tr { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; padding: 12px 0; border-bottom: 1px solid var(--line-soft); }
            .qr-table td { display: flex; flex-direction: column; padding: 0; border: 0; text-align: left; }
            .qr-table td:first-child { grid-column: 1 / -1; font-weight: 700; }
            .qr-table td[data-label]::before { content: attr(data-label); color: var(--muted); font-size: 12px; font-weight: 500; }
        }
    </style>
@endpush

@section('content')
    @php($money = fn (float $amount): string => \App\Services\Orders\OrderQuote::money($amount))
    @php($timezone = config('printing.display_timezone'))
    @php($pages = $bw['pages'] + $color['pages'])
    @php($name = fn (?\App\Models\Customer $customer): string => $customer === null ? 'Mostrador' : ($customer->profile_name ?: 'Sin nombre'))
    <main class="container stack" style="gap: 24px;">
        <div class="report-head">
            <div class="stack" style="gap: 4px;">
                <h1 style="font-size: 26px;">Reportes</h1>
                <p class="muted">Lo que se cobró e imprimió del {{ $from->translatedFormat('j \d\e F') }} al {{ $to->translatedFormat('j \d\e F \d\e Y') }}.</p>
            </div>
            <nav class="report-periods" aria-label="Periodo">
                @foreach ($periods as $key => $label)
                    @continue($key === 'range')
                    <a href="{{ route('operator.print-jobs.reports', ['period' => $key]) }}" @if ($period === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
        </div>

        <form class="report-range" method="GET" action="{{ route('operator.print-jobs.reports') }}">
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

        <section class="card figures" aria-label="Totales">
            <div class="figure">
                <strong>{{ number_format($sheets) }}</strong>
                <span>{{ $sheets === 1 ? 'hoja impresa' : 'hojas impresas' }}</span>
            </div>
            <div class="figure">
                <strong>{{ $money($charged) }}</strong>
                <span>cobrado</span>
            </div>
            <div class="figure">
                <strong>{{ $orders }}</strong>
                <span>{{ $orders === 1 ? 'pedido' : 'pedidos' }}</span>
            </div>
        </section>

        <section class="card ink" aria-labelledby="ink-title">
            <h2 id="ink-title" style="font-size: 16px;">Blanco y negro o color</h2>
            @if ($pages === 0)
                <p class="muted" style="font-size: 14px;">Todavía no se imprime nada en este periodo.</p>
            @else
                <div class="ink-strip" role="img" aria-label="{{ round($bw['pages'] / $pages * 100) }}% blanco y negro, {{ round($color['pages'] / $pages * 100) }}% color">
                    @if ($bw['pages'] > 0) <i class="ink-bw" style="width: {{ round($bw['pages'] / $pages * 100, 1) }}%;"></i> @endif
                    @if ($color['pages'] > 0) <i class="ink-color" style="width: {{ round($color['pages'] / $pages * 100, 1) }}%;"></i> @endif
                </div>
                <div class="ink-legend">
                    <div>
                        <b><span class="ink-swatch" style="background: #3A404B;"></span>{{ round($bw['pages'] / $pages * 100) }}% B/N</b>
                        <span>{{ number_format($bw['pages']) }} {{ $bw['pages'] === 1 ? 'página' : 'páginas' }} · {{ $money($bw['money']) }}</span>
                    </div>
                    <div>
                        <b><span class="ink-swatch" style="background: linear-gradient(90deg, #00A3D9, #E5007E, #FFD400);"></span>{{ round($color['pages'] / $pages * 100) }}% color</b>
                        <span>{{ number_format($color['pages']) }} {{ $color['pages'] === 1 ? 'página' : 'páginas' }} · {{ $money($color['money']) }}</span>
                    </div>
                </div>
                <p class="hint">Por página impresa, a precio de lista. Las páginas sin color de un pedido a color cuentan como B/N.</p>
            @endif
        </section>

        <div class="report-grid">
            <section class="card panel" aria-labelledby="customers-title">
                <h2 id="customers-title">Quién imprime más</h2>
                @if ($customers === [])
                    <p class="empty">Aún no hay clientes con impresiones en este periodo.</p>
                @else
                    <div class="table-wrap">
                        <table class="rank">
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>Cliente</th>
                                    <th class="num orders">Pedidos</th>
                                    <th class="num">Hojas</th>
                                    <th class="num">Cobrado</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($customers as $index => $row)
                                    <tr>
                                        <td class="num">{{ $index + 1 }}</td>
                                        <td>
                                            <div class="who">
                                                <b>{{ $name($row['customer']) }}</b>
                                                @if ($row['customer']->phone) <small class="num">{{ $row['customer']->formattedPhone() }}</small> @endif
                                                @include('operator.print-jobs._standing', ['standing' => $row['standing']])
                                            </div>
                                        </td>
                                        <td class="num orders">{{ $row['orders'] }}</td>
                                        <td class="num">{{ number_format($row['sheets']) }}</td>
                                        <td class="num">{{ $money($row['charged']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            <section class="card panel" aria-labelledby="searches-title">
                <h2 id="searches-title">Lo que más buscan</h2>
                <div class="searches">
                    @foreach (['Imágenes' => $imageSearches, 'Monografías' => $topicSearches, 'Sopas de letras y crucigramas' => $puzzleSearches] as $title => $rows)
                        <div>
                            <h3>{{ $title }}</h3>
                            @if ($rows === [])
                                <p class="empty">Nadie ha pedido {{ mb_strtolower($title) }} en este periodo.</p>
                            @else
                                @php($top = max(1, $rows[0]['count']))
                                <div class="stack">
                                    @foreach ($rows as $row)
                                        <div class="bar">
                                            <span>{{ $row['name'] }}</span>
                                            <span>{{ $row['count'] }}</span>
                                            <i style="width: {{ round($row['count'] / $top * 100, 1) }}%;" aria-hidden="true"></i>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach

                    @if ($chosenImages !== [])
                        <div>
                            <h3>Imágenes más elegidas</h3>
                            <div class="chosen">
                                @foreach ($chosenImages as $row)
                                    <figure>
                                        <img src="{{ route('operator.print-jobs.images.thumb', $row['image']) }}" alt="{{ \Illuminate\Support\Str::limit($row['image']->tags, 60) }}" loading="lazy">
                                        <figcaption><b class="num">{{ $row['count'] }}×</b> {{ \Illuminate\Support\Str::limit($row['image']->tags, 40) }}</figcaption>
                                    </figure>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            </section>
        </div>

        <section class="card panel" aria-labelledby="qr-title">
            <h2 id="qr-title">Quién llega por los códigos QR</h2>
            @if (collect($qr)->every(fn (array $row): bool => $row['scans'] + $row['wrote'] + $row['orders'] === 0))
                <p class="empty">Nadie ha llegado por un código en este periodo. Imprime el cartel de WhatsApp desde el mostrador y pégalo donde se vea.</p>
            @else
                <div class="table-wrap">
                    <table class="qr-table">
                        <thead>
                            <tr>
                                <th>Dónde está el código</th>
                                <th class="num money">Escaneos</th>
                                <th class="num money">Escribieron</th>
                                <th class="num money">Nuevos</th>
                                <th class="num money">Pedidos</th>
                                <th class="num money">Cobrado</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($qr as $row)
                                <tr>
                                    <td>{{ $row['source']->label() }}</td>
                                    <td class="num money" data-label="Escaneos">{{ number_format($row['scans']) }}</td>
                                    <td class="num money" data-label="Escribieron">{{ number_format($row['wrote']) }}</td>
                                    <td class="num money" data-label="Nuevos">{{ number_format($row['new']) }}</td>
                                    <td class="num money" data-label="Pedidos">{{ number_format($row['orders']) }}</td>
                                    <td class="num money" data-label="Cobrado">{{ $money($row['charged']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="hint">«Escribieron» son clientes distintos y «Nuevos», los que nunca habían escrito al bot. Se cuentan los pedidos cobrados que empezaron en los {{ \App\Models\QrArrival::ORDER_DAYS }} días después de llegar por el código.</p>
            @endif
        </section>

        <section class="stack" style="gap: 10px;" aria-labelledby="left-title">
            <div class="row" style="gap: 10px; align-items: baseline; flex-wrap: wrap;">
                <h2 id="left-title" style="font-size: 18px;">Pedidos sin recoger</h2>
                @if ($leftBehind !== [])
                    <span class="muted">{{ count($leftBehind) }} {{ count($leftBehind) === 1 ? 'pedido venció' : 'pedidos vencieron' }} sin cobrarse · {{ $money($leftBehindValue) }}</span>
                @endif
            </div>
            @if ($leftBehind === [])
                <div class="card muted" style="padding: 18px 20px;">Ningún pedido venció sin recoger en este periodo.</div>
            @else
                <div class="table-wrap">
                    <table style="min-width: 560px;">
                        <thead>
                            <tr>
                                <th>Venció</th>
                                <th>Folio</th>
                                <th>Cliente</th>
                                <th class="num money">Valor</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($leftBehind as $row)
                                <tr>
                                    <td class="muted num" style="white-space: nowrap;">{{ $row['at']->timezone($timezone)->format('d/m H:i') }}</td>
                                    <td class="num">#{{ $row['folio'] }}</td>
                                    <td>{{ $name($row['customer']) }}@if ($row['customer']?->phone) <span class="muted num">· {{ $row['customer']->formattedPhone() }}</span> @endif</td>
                                    <td class="num money">{{ $money($row['value']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </main>
@endsection
