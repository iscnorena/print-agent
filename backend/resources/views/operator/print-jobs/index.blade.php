@extends('layouts.app')

@section('title', 'Mostrador')

@section('header')
    @include('partials.staff-header', ['active' => 'counter'])
@endsection

@push('styles')
    <style>
        .ready-card { display: flex; flex-wrap: wrap; align-items: center; gap: 16px; padding: 16px 18px; }
        .ready-folio { display: flex; flex-direction: column; gap: 2px; min-width: 120px; }
        .ready-folio span:last-child { font-size: 24px; font-weight: 800; font-variant-numeric: tabular-nums; }
        .ready-info { display: flex; flex-direction: column; gap: 4px; flex: 1 1 240px; min-width: 0; }
        .ready-total { display: flex; flex-direction: column; gap: 2px; min-width: 80px; }
        .ready-total span:last-child { font-size: 22px; font-weight: 800; font-variant-numeric: tabular-nums; }
        .ready-total span.unpriced { font-size: 15px; font-weight: 800; color: var(--warn); }
        .paper-note { align-self: flex-start; font-size: 13px; font-weight: 700; color: var(--warn); background: var(--warn-bg); padding: 2px 10px; border-radius: 999px; }
        .money-input { display: flex; align-items: center; gap: 6px; font-size: 28px; font-weight: 800; }
        .money-input input { width: 160px; font-size: 28px; font-weight: 800; font-variant-numeric: tabular-nums; }
        .reasons { display: grid; gap: 8px; }
        .image-search { display: flex; flex-direction: column; gap: 10px; padding-top: 4px; }
        .image-search-bar { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; gap: 8px; }
        .image-search-bar .input { min-height: 44px; }
        @media (max-width: 420px) { .image-search-bar { grid-template-columns: 1fr auto; } .image-search-bar input { grid-column: 1 / -1; } }
        .image-results { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
        .image-results:empty { display: none; }
        .image-pick { position: relative; aspect-ratio: 1; padding: 0; border: 2px solid var(--line); border-radius: 10px; background: #fff; overflow: hidden; cursor: pointer; }
        .image-pick img { width: 100%; height: 100%; object-fit: contain; display: block; }
        .image-pick[aria-pressed="true"] { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
        .image-pick[aria-pressed="true"]::after { content: '✓'; position: absolute; top: 4px; right: 4px; width: 22px; height: 22px; border-radius: 50%; background: var(--accent); color: #fff; font-size: 13px; font-weight: 800; display: grid; place-items: center; }
        .image-uses { position: absolute; left: 4px; bottom: 4px; padding: 1px 7px; border-radius: 999px; background: rgba(17, 24, 39, .78); color: #fff; font-size: 11px; font-weight: 700; }
        .image-pick:focus-visible { outline: 3px solid var(--accent-line); outline-offset: 2px; }
        .reasons label { display: flex; align-items: center; gap: 10px; min-height: 44px; padding: 0 12px; border: 1px solid var(--line); border-radius: var(--radius); cursor: pointer; }
        .reasons label:has(input:checked) { border-color: var(--accent); background: var(--accent-soft); }
        .reprint-what { grid-template-columns: 1fr 1fr; }
        .reprint-doc label { display: flex; justify-content: space-between; gap: 12px; }
        .reprint-doc label span { min-width: 0; overflow-wrap: anywhere; }
        .reprint-doc label small { flex-shrink: 0; font-weight: 600; color: var(--muted); font-variant-numeric: tabular-nums; }
        .search { display: flex; align-items: center; gap: 8px; min-height: 44px; padding: 0 12px; background: var(--surface); border: 1px solid var(--field); border-radius: var(--radius); width: 280px; max-width: 100%; }
        .search:focus-within { outline: 3px solid var(--accent-line); outline-offset: 2px; }
        .search input { flex-grow: 1; min-width: 0; border: 0; font: inherit; font-size: 15px; color: var(--ink); background: transparent; outline: none; }
        .standing-legend { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 16px; font-size: 13px; color: var(--muted); margin-top: -4px; }
        .standing-legend .legend-item { display: inline-flex; align-items: center; gap: 6px; }
        .standing-legend .standing { margin-left: 0; }
        .count { font-size: 14px; font-weight: 700; color: var(--accent-ink); background: var(--accent-soft); padding: 2px 10px; border-radius: 999px; }
        .printer-alert { display: flex; gap: 12px; align-items: flex-start; font-size: 16px; border: 2px solid currentColor; }
        .dialog-total { margin-right: auto; align-self: center; font-size: 22px; font-weight: 800; font-variant-numeric: tabular-nums; }
        .dialog-total small { display: block; font-size: 12px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; }
        .agent-card.needs-update { border-color: #F3C77E; background: #FFF8EB; }
        .agent-cta { animation: agent-call 1.6s ease-out 3; }
        @keyframes agent-call {
            0% { box-shadow: 0 0 0 0 color-mix(in srgb, var(--accent) 55%, transparent); }
            100% { box-shadow: 0 0 0 12px color-mix(in srgb, var(--accent) 0%, transparent); }
        }
        @media (prefers-reduced-motion: reduce) { .agent-cta { animation: none; } }
        .agent-status { display: flex; align-items: center; gap: 8px; font-size: 14px; }
        .agent-dot { width: 9px; height: 9px; border-radius: 50%; flex-shrink: 0; background: var(--muted); }
        .agent-status.is-current .agent-dot { background: #1F9D55; }
        .agent-status.is-old .agent-dot { background: #D97706; }
        .shop-state { display: flex; align-items: center; gap: 10px; font-size: 17px; font-weight: 700; }
        .shop-state .agent-dot { width: 11px; height: 11px; }
        .shop-state.is-open .agent-dot { background: #1F9D55; }
        .shop-state.is-closed .agent-dot { background: #D97706; }
        .shop-toggle { border: 1px solid var(--line); }
        .qr-box { display: flex; justify-content: center; padding: 12px; background: #FFFFFF; border: 1px solid var(--line); border-radius: 16px; }
        .qr-box img { width: 240px; height: 240px; }
        @media print {
            body > *:not(dialog) { display: none !important; }
            #qr-dialog { position: static; box-shadow: none; width: auto; }
            #qr-dialog .dialog-foot, #qr-dialog .icon-btn { display: none; }
        }
        .switches { display: flex; flex-direction: column; }
        .switch { display: flex; align-items: center; justify-content: space-between; gap: 12px; min-height: 52px; padding: 6px 0; cursor: pointer; }
        .switch + .switch, .cashier-accounts li + li { border-top: 1px solid var(--line-soft); }
        .switch b, .cashier-accounts b { display: block; font-size: 15px; font-weight: 600; overflow-wrap: anywhere; }
        .switch input { appearance: none; flex-shrink: 0; position: relative; width: 46px; height: 28px; margin: 0; border-radius: 999px; background: var(--field); cursor: pointer; transition: background .15s; }
        .switch input::after { content: ""; position: absolute; top: 3px; left: 3px; width: 22px; height: 22px; border-radius: 50%; background: #fff; transition: transform .15s; }
        .switch input:checked { background: var(--accent); }
        .switch input:checked::after { transform: translateX(18px); }
        .switch:has(input:disabled), .switch input:disabled { cursor: not-allowed; }
        .switch:has(input:disabled) b { color: var(--muted); }
        .switch input:disabled { opacity: .5; }
        .switch input:focus-visible { outline: 3px solid var(--accent-line); outline-offset: 2px; }
        .cashier-accounts { list-style: none; margin: 0; padding: 6px 0 0; border-top: 1px solid var(--line); }
        .cashier-accounts li { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 6px 0; }
        .cashier-accounts .hint { display: block; overflow-wrap: anywhere; }
        .cashier-accounts .account-warn { color: var(--warn, #8A5300); font-weight: 600; }
        .cashier-accounts .account-actions { display: flex; flex-direction: column; align-items: flex-end; flex-shrink: 0; }
        .cashier-new summary { cursor: pointer; min-height: 40px; display: flex; align-items: center; font-size: 14px; font-weight: 700; color: var(--accent-ink); }
        @media (prefers-reduced-motion: reduce) { .switch input, .switch input::after { transition: none; } }
    </style>
@endpush

@section('content')
    <main class="container stack" style="gap: 24px;">
        @if (session('status'))
            <div class="alert alert-ok" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->queue->any())
            <div class="alert alert-error" role="alert">
                @foreach ($errors->queue->all() as $message) <div>{{ $message }}</div> @endforeach
            </div>
        @endif
        @if ($errors->default->any())
            <div class="alert alert-error" role="alert">Revisa el formulario de "Imprimir ahora".</div>
        @endif

        @if ($business->isClosedToday())
            <div class="alert alert-warn" role="status">Hoy está cerrado. El bot toma los pedidos y avisa que abren {{ $business->nextOpeningText() }}.</div>
        @endif

        <div id="printer-alerts" class="stack" style="gap: 10px;" aria-live="assertive">
            @include('operator.print-jobs._alerts')
        </div>

        <div class="split">
            <section class="split-main stack" style="gap: 14px;" aria-labelledby="ready-title">
                <div class="row" style="justify-content: space-between;">
                    <div class="row" style="gap: 10px;">
                        <h1 id="ready-title" style="font-size: 22px;">Por imprimir</h1>
                        <span class="count" id="ready-count">{{ $readyOrders->count() + $readyJobs->count() }} esperando</span>
                    </div>
                    <label class="search">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#5B6474" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                        <span class="sr-only">Buscar por folio, teléfono o nombre</span>
                        <input id="ready-search" type="search" placeholder="Folio o teléfono" autocomplete="off">
                    </label>
                </div>
                <p class="standing-legend" aria-label="Qué significa el color de cada cliente">
                    @foreach (\App\Enums\CustomerStanding::cases() as $kind)
                        <span class="legend-item">
                            @include('operator.print-jobs._standing', ['standing' => ['standing' => $kind, 'pickedUp' => 0, 'leftBehind' => 0]])
                            <span>{{ $kind->meaning() }}</span>
                        </span>
                    @endforeach
                </p>
                <div id="ready" class="stack" style="gap: 12px;">
                    @include('operator.print-jobs._ready')
                </div>
                <p id="no-match" class="card muted" style="text-align: center; padding: 20px;" hidden>Ningún trabajo coincide con la búsqueda.</p>
            </section>

            <aside class="split-side stack">
                <section class="card stack" style="gap: 12px;" aria-labelledby="hours-title">
                    <h2 id="hours-title" class="sr-only">Horario de hoy</h2>
                    @php $open = $business->isOpen(); @endphp
                    <div class="stack" style="gap: 2px;">
                        <p class="shop-state {{ $open ? 'is-open' : 'is-closed' }}"><span class="agent-dot" aria-hidden="true"></span>{{ $open ? 'Abierto' : 'Cerrado' }}</p>
                        <p class="hint">
                            @if ($open)
                                {{ ucfirst($business->closingTodayText()) }}.
                            @elseif ($business->nextOpeningText() !== null)
                                Abre {{ $business->nextOpeningText() }}. El bot toma los pedidos y avisa el horario.
                            @endif
                        </p>
                    </div>
                    @if (auth()->user()->isCashier())
                        {{-- Closing the shop is not up to the cashiers. --}}
                    @elseif ($business->isClosedToday())
                        <form method="POST" action="{{ route('operator.print-jobs.reopen') }}">
                            @csrf
                            <button type="submit" class="btn btn-ghost shop-toggle">Volver a abrir</button>
                        </form>
                    @elseif ($open)
                        <form method="POST" action="{{ route('operator.print-jobs.close-today') }}" onsubmit="return confirm('¿Cerrar por hoy? El bot avisará a los clientes nuevos cuándo vuelven a abrir.')">
                            @csrf
                            <button type="submit" class="btn btn-ghost shop-toggle">Cerrar hoy</button>
                        </form>
                    @endif
                </section>

                @if ($printers->isNotEmpty() || ! $business->isHosted())
                <section class="card stack" style="gap: 14px;" aria-labelledby="direct-title">
                    <div class="stack" style="gap: 2px;">
                        <h2 id="direct-title">Imprimir ahora</h2>
                        <p class="hint">Sube un documento o varias fotos y sale directo en la impresora.</p>
                    </div>
                    @if ($printers->isEmpty())
                        <div class="alert alert-warn">No hay impresoras activas en este negocio.</div>
                    @else
                        <form id="print-form" class="stack" style="gap: 14px;" method="POST" action="{{ route('operator.print-jobs.store') }}" enctype="multipart/form-data">
                            @csrf
                            @include('partials.dropzone', ['inputId' => 'direct-file', 'prompt' => 'Elegir archivo o fotos'])
                            @foreach (array_unique([...$errors->get('files'), ...array_merge(...array_values($errors->get('files.*')))]) as $message) <div class="error">{{ $message }}</div> @endforeach
                            @if ($imageSearch)
                                @include('operator.print-jobs._image-search')
                            @endif

                            @include('partials.images-per-sheet', ['inputId' => 'direct-per-sheet', 'small' => true])

                            @if ($printers->count() > 1)
                                <div class="field">
                                    <label for="printer_id">Impresora</label>
                                    <select id="printer_id" name="printer_id" class="input">
                                        @foreach ($printers as $printer)
                                            <option value="{{ $printer->id }}" data-color="{{ $printer->supports_color ? 1 : 0 }}" data-duplex="{{ $printer->supports_duplex ? 1 : 0 }}" @selected(old('printer_id') == $printer->id)>{{ $printer->name }} — {{ $printer->isOnline() ? 'conectada' : 'sin conexión' }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @else
                                <input type="hidden" id="printer_id" name="printer_id" value="{{ $printers->first()->id }}" data-color="{{ $printers->first()->supports_color ? 1 : 0 }}" data-duplex="{{ $printers->first()->supports_duplex ? 1 : 0 }}">
                            @endif
                            @error('printer_id') <div class="error">{{ $message }}</div> @enderror

                            <div class="grid-2">
                                <div class="field">
                                    <label for="direct-copies" style="font-size: 13px;">Copias</label>
                                    <input id="direct-copies" class="input" type="number" name="copies" min="1" max="100" value="{{ old('copies', 1) }}" required>
                                </div>
                                <div class="field" data-documents-only>
                                    <label for="direct-pages" style="font-size: 13px;">Páginas</label>
                                    <input id="direct-pages" class="input" type="text" name="page_range" value="{{ old('page_range') }}" placeholder="Todas" inputmode="numeric">
                                </div>
                                <div class="field">
                                    <label for="direct-duplex" style="font-size: 13px;">Caras</label>
                                    <select id="direct-duplex" name="duplex" class="input">
                                        <option value="simplex" @selected(old('duplex') === 'simplex')>Una cara</option>
                                        <option value="long" @selected(old('duplex') === 'long')>Doble (borde largo)</option>
                                        <option value="short" @selected(old('duplex') === 'short')>Doble (borde corto)</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="direct-color" style="font-size: 13px;">Tinta</label>
                                    <select id="direct-color" name="color" class="input">
                                        <option value="0">B/N</option>
                                        <option value="1" @selected(old('color'))>Color</option>
                                    </select>
                                </div>
                            </div>
                            @foreach (['copies', 'page_range', 'duplex', 'color'] as $field)
                                @error($field) <div class="error">{{ $message }}</div> @enderror
                            @endforeach

                            <button type="submit" class="btn btn-dark">Imprimir</button>
                        </form>
                    @endif
                </section>
                @endif

                @unless (auth()->user()->isCashier())
                @include('operator.print-jobs._cashier-screen')

                <section class="card stack" style="gap: 10px;" aria-labelledby="phone-alerts-title">
                    <div class="stack" style="gap: 2px;">
                        <h2 id="phone-alerts-title" style="font-size: 15px;">Avisos en tu celular</h2>
                        <p class="hint">{{ $business->isHosted() ? 'Por Telegram, cuando llega un pedido nuevo por WhatsApp.' : 'Por Telegram, si una impresora deja de funcionar y cuando vuelve en el horario de la papelería.' }}</p>
                    </div>
                    @if ($telegramLink === null)
                        <p class="hint">Falta configurar el bot de Telegram en el servidor.</p>
                    @else
                        @php
                            $chats = count($business->telegram_chat_ids ?? []);
                        @endphp
                        <p style="font-size: 14px; font-weight: 600;">{{ $chats === 0 ? 'Nadie recibe avisos todavía.' : ($chats === 1 ? '1 celular recibe los avisos.' : "{$chats} celulares reciben los avisos.") }}</p>
                        <a class="btn btn-outline" href="{{ $telegramLink }}" target="_blank" rel="noopener">Conectar mi Telegram</a>
                        <p class="hint">Ábrelo en el celular y toca <b>Iniciar</b>. Queda listo en un minuto. Cada persona que lo abra recibe los avisos.</p>
                        @if ($chats > 0)
                            <form method="POST" action="{{ route('operator.print-jobs.telegram-off') }}" onsubmit="return confirm('¿Dejar de mandar avisos a todos los celulares?')">
                                @csrf
                                <button type="submit" class="link-btn" style="padding: 0;">Quitar los avisos de todos</button>
                            </form>
                        @endif
                    @endif
                </section>

                @if ($agentVersion !== null && ($printers->isNotEmpty() || ! $business->isHosted()))
                    @php
                        $agentOutdated = $printers->contains(fn ($printer) => $printer->agent_version !== $agentVersion);
                    @endphp
                    <section class="card stack agent-card {{ $agentOutdated ? 'needs-update' : '' }}" style="gap: 10px;" aria-labelledby="agent-title">
                        <div class="stack" style="gap: 2px;">
                            <h2 id="agent-title" style="font-size: 15px;">{{ $agentOutdated ? 'Hay una versión nueva del programa' : 'Programa de la impresora' }}</h2>
                            <p class="hint">El agente que corre en la computadora de la impresora.</p>
                        </div>
                        @foreach ($printers as $printer)
                            @php
                                $current = $printer->agent_version === $agentVersion;
                            @endphp
                            <p class="agent-status {{ $current ? 'is-current' : 'is-old' }}">
                                <span class="agent-dot" aria-hidden="true"></span>
                                <span><b>{{ $printer->name }}:</b> {{ $current ? 'al día' : 'hay una versión nueva' }}</span>
                            </p>
                        @endforeach
                        @if ($agentOutdated)
                            <a class="btn agent-cta" href="{{ route('operator.print-jobs.agent') }}" download>
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11m0 0-4.5-4.5M12 15l4.5-4.5M5 20h14"/></svg>
                                Descargar versión nueva
                            </a>
                        @else
                            <a class="btn btn-outline" href="{{ route('operator.print-jobs.agent') }}" download>Descargar agente</a>
                        @endif
                        <p class="hint">La primera vez: descomprímelo encima de la carpeta del agente y abre <b>instalar.cmd</b>. Después, para actualizar basta con abrir <b>actualizar.cmd</b> en esa computadora.</p>
                    </section>
                @endif

                @if ($business->botNumber() !== null)
                    <form class="card row" style="flex-wrap: nowrap; gap: 14px;" method="POST" action="{{ route('operator.print-jobs.poster') }}">
                        @csrf
                        <span style="width: 48px; height: 48px; border-radius: 12px; background: var(--accent-soft); display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="color: var(--accent);"><path d="M21 11.5a8.5 8.5 0 0 1-12.6 7.4L3 21l2.1-5.4A8.5 8.5 0 1 1 21 11.5z"/></svg>
                        </span>
                        <span class="stack" style="gap: 2px; flex-grow: 1;">
                            <strong style="font-size: 14px;">Cartel de WhatsApp</strong>
                            <span class="hint">Abre el chat del bot. En Reportes ves cuántos llegan.</span>
                        </span>
                        <button type="submit" class="link-btn" style="color: var(--accent); font-weight: 700;">Hacer</button>
                    </form>
                @endif
                @endunless

                @unless ($business->isHosted())
                <section class="card row" style="flex-wrap: nowrap; gap: 14px;">
                    <span style="width: 48px; height: 48px; border-radius: 12px; background: var(--accent-soft); display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="color: var(--accent);"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM18 18h3v3h-3z"/></svg>
                    </span>
                    <span class="stack" style="gap: 2px; flex-grow: 1;">
                        <strong style="font-size: 14px;">QR para subir archivos</strong>
                        <span class="hint">Para quien no usa WhatsApp</span>
                    </span>
                    <button type="button" class="link-btn" style="color: var(--accent); font-weight: 700;" id="qr-open">Ver</button>
                </section>
                @endunless
            </aside>
        </div>

        <section class="card" style="padding-bottom: 6px;" aria-labelledby="recent-title">
            <h2 id="recent-title" style="margin-bottom: 8px;">Últimos trabajos</h2>
            <div id="recent">
                @include('operator.print-jobs._recent')
            </div>
        </section>
    </main>

    {{-- Outside the refreshed lists so a live refresh never wipes them while open. --}}
    <dialog id="queue-dialog" aria-labelledby="queue-title">
        <form id="queue-form" method="POST" data-once>
            @csrf
            <div class="dialog-head">
                <div class="stack" style="gap: 4px; flex-grow: 1; min-width: 0;">
                    <span class="eyebrow">Imprimir folio</span>
                    <h2 id="queue-title" style="font-size: 28px; font-variant-numeric: tabular-nums;"></h2>
                    <span id="queue-customer" style="font-size: 15px; color: var(--ink-2);"></span>
                </div>
                <button type="button" class="icon-btn" aria-label="Cerrar" data-close>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
                </button>
            </div>
            <div class="dialog-body">
                <div class="row" style="flex-wrap: nowrap; padding: 12px; background: var(--bg); border-radius: var(--radius);">
                    <span id="queue-file" class="file-name" style="font-size: 15px; flex-grow: 1;"></span>
                </div>
                @include('operator.print-jobs._paper-choice')
                <p class="hint">Puedes ajustar las opciones antes de imprimir.</p>

                <div class="row" style="justify-content: space-between;">
                    <span class="label" id="queue-copies-label" style="font-size: 15px;">Copias</span>
                    @include('partials.stepper', ['inputId' => 'queue-copies', 'value' => 1, 'labelledBy' => 'queue-copies-label'])
                </div>

                <div class="grid-2" style="gap: 14px;">
                    <fieldset class="field" style="border: 0; padding: 0; margin: 0;">
                        <legend class="label" style="margin-bottom: 8px;">Caras</legend>
                        <div class="segmented">
                            <label><input type="radio" name="duplex" value="simplex"><span>Una</span></label>
                            <label><input type="radio" name="duplex" value="long"><span>Doble</span></label>
                        </div>
                    </fieldset>
                    <fieldset class="field" style="border: 0; padding: 0; margin: 0;">
                        <legend class="label" style="margin-bottom: 8px;">Tinta</legend>
                        <div class="segmented">
                            <label><input type="radio" name="color" value="0"><span>B/N</span></label>
                            <label><input type="radio" name="color" value="1"><span>Color</span></label>
                        </div>
                    </fieldset>
                </div>

                <div class="field">
                    <label for="queue-pages">Páginas</label>
                    <input id="queue-pages" class="input" type="text" name="page_range" placeholder="Todas" inputmode="numeric">
                </div>
            </div>
            <div class="dialog-foot">
                <span class="dialog-total" id="queue-total" hidden></span>
                <button type="button" class="btn btn-ghost" data-close>Cancelar</button>
                <button type="submit" class="btn">@include('partials.printer-icon') Imprimir</button>
            </div>
        </form>
    </dialog>

    <dialog id="charge-dialog" aria-labelledby="charge-title">
        <form id="charge-form" method="POST" data-once>
            @csrf
            <div class="dialog-head">
                <div class="stack" style="gap: 4px; flex-grow: 1; min-width: 0;">
                    <span class="eyebrow" id="charge-eyebrow">Cobrar e imprimir · WhatsApp</span>
                    <h2 id="charge-title" style="font-size: 28px; font-variant-numeric: tabular-nums;"></h2>
                    <span id="charge-customer" style="font-size: 15px; color: var(--ink-2);"></span>
                </div>
                <button type="button" class="icon-btn" aria-label="Cerrar" data-close>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
                </button>
            </div>
            <div class="dialog-body">
                <div class="stack" style="gap: 4px; padding: 12px; background: var(--bg); border-radius: var(--radius);">
                    <span id="charge-files" class="file-name" style="font-size: 15px;"></span>
                    <span id="charge-options" class="hint"></span>
                </div>
                <span id="charge-paper" class="paper-note" hidden></span>
                @include('operator.print-jobs._paper-choice')
                <div class="field">
                    <label for="charge-amount">Total a cobrar</label>
                    <div class="money-input">$ <input id="charge-amount" class="input" type="text" name="amount" inputmode="decimal" autocomplete="off" required></div>
                    <span class="hint" id="charge-hint">Es lo que cotizó el bot. Cámbialo si cobras otra cantidad; las dos quedan registradas.</span>
                </div>
            </div>
            <div class="dialog-foot">
                <button type="button" class="btn btn-ghost" data-close>Cancelar</button>
                <button type="submit" class="btn"><span id="charge-icon">@include('partials.printer-icon')</span> <span id="charge-submit">Cobrar e imprimir</span></button>
            </div>
        </form>
    </dialog>

    <dialog id="reprint-dialog" aria-labelledby="reprint-title">
        <form id="reprint-form" method="POST" data-once>
            @csrf
            <div class="dialog-head">
                <div class="stack" style="gap: 4px; flex-grow: 1; min-width: 0;">
                    <span class="eyebrow">Reimprimir sin cobrar</span>
                    <h2 id="reprint-title" style="font-size: 28px; font-variant-numeric: tabular-nums;"></h2>
                    <span id="reprint-files" class="file-name" style="font-size: 15px; color: var(--ink-2);"></span>
                </div>
                <button type="button" class="icon-btn" aria-label="Cerrar" data-close>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
                </button>
            </div>
            <div class="dialog-body">
                <fieldset class="field" style="border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 8px;">¿Por qué se reimprime?</legend>
                    <div class="reasons">
                        @foreach ($reprintReasons as $reason)
                            <label><input type="radio" name="reason" value="{{ $reason->value }}" required> {{ $reason->label() }}</label>
                        @endforeach
                    </div>
                </fieldset>
                <fieldset class="field" style="border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 8px;">¿Qué se reimprime?</legend>
                    <div class="reasons reprint-what">
                        <label><input type="radio" name="what" value="all" checked> Todo</label>
                        <label><input type="radio" name="what" value="pages"> Solo algunas páginas</label>
                    </div>
                </fieldset>
                <div id="reprint-pages" class="stack" style="gap: 12px;" hidden></div>
                @include('operator.print-jobs._paper-alert')
                <p class="hint" id="reprint-hint"></p>
            </div>
            <div class="dialog-foot">
                <button type="button" class="btn btn-ghost" data-close>Cancelar</button>
                <button type="submit" class="btn">@include('partials.printer-icon') Reimprimir</button>
            </div>
        </form>
    </dialog>

    <dialog id="qr-dialog" aria-labelledby="qr-title">
        <div class="dialog-head">
            <div class="stack" style="gap: 4px; flex-grow: 1;">
                <span class="eyebrow">{{ $business->name }}</span>
                <h2 id="qr-title" style="font-size: 22px;">Escanea para enviar tu archivo</h2>
            </div>
            <button type="button" class="icon-btn" aria-label="Cerrar" data-close>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </div>
        <div class="dialog-body" style="align-items: center; text-align: center;">
            <div class="qr-box"><img src="{{ route('operator.print-jobs.qr') }}" alt="Código QR de {{ $business->url('/subir') }}" loading="lazy"></div>
            <p style="font-size: 15px; font-weight: 700; word-break: break-all;">{{ $business->url('/subir') }}</p>
            <p class="hint">Sube tu archivo o tus fotos desde el celular y recógelo con tu folio.</p>
        </div>
        <div class="dialog-foot">
            <button type="button" class="btn btn-ghost" data-close>Cerrar</button>
            <button type="button" class="btn btn-dark" onclick="window.print()">Imprimir QR</button>
        </div>
    </dialog>
@endsection

@push('scripts')
    @php
        $pricing = [
            'gray' => $business->pagePrice(\App\Enums\PageClass::Gray),
            'half' => $business->pagePrice(\App\Enums\PageClass::ColorHalf),
            'full' => $business->pagePrice(\App\Enums\PageClass::ColorFull),
            'oficioExtra' => (float) $business->price_oficio_extra,
            'minColor' => (float) config('documents.min_color_area'),
            'halfArea' => (float) config('documents.half_page_area'),
        ];
    @endphp
    @include('partials.form-scripts')
    <script>
        (() => {
            // Color and both sides are only offered when the chosen printer can do them.
            const printer = document.getElementById('printer_id');
            const directColor = document.getElementById('direct-color');
            const directDuplex = document.getElementById('direct-duplex');
            const syncCapabilities = () => {
                const source = printer.tagName === 'SELECT' ? printer.selectedOptions[0] : printer;
                const supportsColor = source.dataset.color === '1';
                directColor.querySelector('option[value="1"]').disabled = !supportsColor;
                if (!supportsColor) directColor.value = '0';
                const supportsDuplex = source.dataset.duplex === '1';
                directDuplex.querySelectorAll('option:not([value="simplex"])').forEach((option) => { option.disabled = !supportsDuplex; });
                directDuplex.closest('.field').hidden = !supportsDuplex;
                if (!supportsDuplex) directDuplex.value = 'simplex';
            };
            if (printer && directColor && directDuplex) {
                printer.addEventListener('change', syncCapabilities);
                syncCapabilities();
            }

            document.querySelectorAll('dialog [data-close]').forEach((button) => {
                button.addEventListener('click', () => button.closest('dialog').close());
            });

            // Oficio paper is loaded by hand: the form is not sent until they say it is there.
            const showOficioAlert = (form, show) => {
                const alert = form.querySelector('[data-oficio-alert]');
                const loaded = alert.querySelector('input');
                alert.hidden = !show;
                loaded.checked = false;
                loaded.disabled = !show;
                loaded.required = show;
            };
            // data-oficio: "choose" (all oficio), "mixed" (with other files), "old-agent" or empty.
            const PAPER_NOTES = {
                mixed: 'El pedido mezcla oficio con otros archivos: todo sale en hoja carta. Para el oficio en su papel, descárgalo e imprímelo a mano.',
                'old-agent': 'El archivo es tamaño oficio y saldrá más chico, en hoja carta. Para imprimir en papel oficio hay que actualizar el agente de la computadora de la impresora.',
            };
            const setPaper = (form, oficio) => {
                const choose = oficio === 'choose';
                form.querySelector('[data-paper-choice]').hidden = !choose;
                form.querySelector(`input[name=paper][value=${choose ? 'oficio' : 'letter'}]`).checked = true;
                const note = form.querySelector('[data-paper-note]');
                note.textContent = PAPER_NOTES[oficio] || '';
                note.hidden = !note.textContent;
                showOficioAlert(form, choose);
            };
            document.querySelectorAll('input[name=paper]').forEach((radio) => {
                radio.addEventListener('change', () => showOficioAlert(radio.form, radio.value === 'oficio'));
            });

            // The total as the operator changes copies, ink or pages: same rules as the server
            // (PageClass and PrintJob::pagesInRange).
            const PRICING = @json($pricing);
            const pagesInRange = (range, total) => {
                if (!range.trim()) return [...Array(total).keys()].map((i) => i + 1);
                const pages = new Set();
                for (const part of range.replace(/\s+/g, '').split(',')) {
                    const ends = part.split('-').map(Number);
                    if (ends.some(Number.isNaN)) return [];
                    for (let page = Math.max(1, Math.min(...ends)); page <= Math.min(total, Math.max(...ends)); page++) pages.add(page);
                }
                return [...pages];
            };
            const pagePrice = (area, color) => !color || area < PRICING.minColor ? PRICING.gray : (area <= PRICING.halfArea ? PRICING.half : PRICING.full);
            const money = (amount) => '$' + (Number.isInteger(amount) ? amount : amount.toFixed(2));
            let queueAreas = null;
            const showQueueTotal = () => {
                const total = document.getElementById('queue-total');
                total.hidden = !queueAreas;
                if (!queueAreas) return;
                const color = queueForm.querySelector('input[name=color]:checked')?.value === '1';
                const copies = Math.max(1, parseInt(document.getElementById('queue-copies').value, 10) || 1);
                const pages = pagesInRange(document.getElementById('queue-pages').value, queueAreas.length);
                const extra = queueForm.querySelector('input[name=paper]:checked')?.value === 'oficio' ? PRICING.oficioExtra : 0;
                const amount = Math.round(pages.reduce((sum, page) => sum + pagePrice(queueAreas[page - 1], color) + extra, 0) * copies * 100) / 100;
                total.innerHTML = '<small>Total</small>' + (pages.length ? money(amount) : '—');
            };

            // "Imprimir" on a customer's job: confirm or adjust their options first.
            const ready = document.getElementById('ready');
            const queueDialog = document.getElementById('queue-dialog');
            const queueForm = document.getElementById('queue-form');
            ready.addEventListener('click', (event) => {
                const button = event.target.closest('.js-queue');
                if (!button) return;
                const data = button.dataset;
                queueForm.action = data.url;
                document.getElementById('queue-title').textContent = `#${data.folio}`;
                document.getElementById('queue-customer').textContent = data.customer;
                document.getElementById('queue-file').textContent = data.name;
                document.getElementById('queue-copies').value = data.copies;
                document.getElementById('queue-pages').value = data.pages;
                const canDuplex = data.canDuplex === '1';
                const duplex = data.duplex === 'simplex' || !canDuplex ? 'simplex' : 'long';
                queueForm.querySelector('input[name=duplex][value=long]').disabled = !canDuplex;
                queueForm.querySelector('input[name=duplex]').closest('fieldset').hidden = !canDuplex;
                queueForm.querySelector(`input[name=duplex][value=${duplex}]`).checked = true;
                queueForm.querySelector(`input[name=color][value="${data.color}"]`).checked = true;
                setPaper(queueForm, data.oficio);
                queueAreas = data.areas && data.areas !== 'null' ? JSON.parse(data.areas) : null;
                showQueueTotal();
                queueDialog.showModal();
            });

            ['input', 'change', 'click'].forEach((type) => queueForm.addEventListener(type, () => setTimeout(showQueueTotal)));

            // "Cobrar e imprimir" on a WhatsApp order: confirm or adjust the total.
            const chargeDialog = document.getElementById('charge-dialog');
            const chargeForm = document.getElementById('charge-form');
            ready.addEventListener('click', (event) => {
                const button = event.target.closest('.js-charge');
                if (!button) return;
                const data = button.dataset;
                chargeForm.action = data.url;
                document.getElementById('charge-title').textContent = `#${data.folio}`;
                document.getElementById('charge-customer').textContent = data.customer;
                document.getElementById('charge-files').textContent = data.files;
                document.getElementById('charge-options').textContent = data.options;
                const paper = document.getElementById('charge-paper');
                paper.hidden = !data.paper;
                paper.textContent = data.paper ? `Papel ${data.paper}: cobrar aparte` : '';
                const amount = document.getElementById('charge-amount');
                amount.value = data.total === '' ? '' : (Number(data.total) % 1 === 0 ? String(Number(data.total)) : data.total);
                // Without a printer here it is only charged; with no quote the shop writes its price.
                const byHand = data.byHand === '1';
                document.getElementById('charge-eyebrow').textContent = byHand ? 'Cobrar · WhatsApp' : 'Cobrar e imprimir · WhatsApp';
                document.getElementById('charge-submit').textContent = byHand ? 'Cobrar' : 'Cobrar e imprimir';
                document.getElementById('charge-icon').hidden = byHand;
                document.getElementById('charge-hint').textContent = data.total === ''
                    ? 'Escribe lo que cobras por este pedido; queda registrado.'
                    : 'Es lo que cotizó el bot. Cámbialo si cobras otra cantidad; las dos quedan registradas.';
                setPaper(chargeForm, data.oficio);
                chargeExtra = Number(data.oficioExtra || 0);
                chargeOnOficio = chargePaperIsOficio();
                chargeDialog.showModal();
                amount.select();
            });

            // The order is priced on oficio paper: on letter it costs less.
            let chargeExtra = 0;
            let chargeOnOficio = false;
            const chargePaperIsOficio = () => chargeForm.querySelector('input[name=paper]:checked')?.value === 'oficio';
            chargeForm.addEventListener('change', (event) => {
                if (event.target.name !== 'paper' || !chargeExtra) return;
                const onOficio = chargePaperIsOficio();
                if (onOficio === chargeOnOficio) return;
                const amount = document.getElementById('charge-amount');
                const value = Math.max(0, Math.round(((Number(amount.value) || 0) + (onOficio ? chargeExtra : -chargeExtra)) * 100) / 100);
                amount.value = Number.isInteger(value) ? String(value) : value.toFixed(2);
                chargeOnOficio = onOficio;
            });

            // "Reimprimir" on a printed WhatsApp order: ask why.
            const reprintDialog = document.getElementById('reprint-dialog');
            const reprintForm = document.getElementById('reprint-form');
            document.getElementById('recent').addEventListener('click', (event) => {
                const button = event.target.closest('.js-reprint');
                if (!button) return;
                reprintForm.action = button.dataset.url;
                reprintForm.reset();
                showOficioAlert(reprintForm, button.dataset.oficio === '1');
                document.getElementById('reprint-title').textContent = `#${button.dataset.folio}`;
                document.getElementById('reprint-files').textContent = button.dataset.files;
                const pagesBox = document.getElementById('reprint-pages');
                pagesBox.replaceChildren(...JSON.parse(button.dataset.docs || '[]').map((doc, index) => {
                    const field = document.createElement('div');
                    field.className = 'field reprint-doc';
                    const label = document.createElement('label');
                    label.htmlFor = `reprint-pages-${index}`;
                    const name = document.createElement('span');
                    name.textContent = doc.name;
                    const pages = document.createElement('small');
                    pages.textContent = `págs. ${doc.pages}`;
                    label.append(name, pages);
                    const input = document.createElement('input');
                    input.className = 'input';
                    input.id = `reprint-pages-${index}`;
                    input.name = `pages[${index}]`;
                    input.inputMode = 'numeric';
                    input.autocomplete = 'off';
                    input.placeholder = 'Ej. 3 o 3-4';
                    field.append(label, input);
                    return field;
                }));
                showReprintPages(false);
                reprintDialog.showModal();
            });
            const showReprintPages = (some) => {
                const pagesBox = document.getElementById('reprint-pages');
                pagesBox.hidden = !some;
                document.getElementById('reprint-hint').textContent = some
                    ? 'Cada página elegida sale una vez. Deja vacío lo que no se reimprime. Queda registrado para el reporte de merma.'
                    : 'Se imprime otra vez todo con las mismas opciones. Queda registrado para el reporte de merma.';
                if (some) pagesBox.querySelector('input')?.focus();
            };
            reprintForm.addEventListener('change', (event) => {
                if (event.target.name === 'what') showReprintPages(event.target.value === 'pages');
            });

            // An oficio file just uploaded here: ask for its paper right away.
            @if (session('open_job'))
                ready.querySelector('.js-queue[data-id="{{ (int) session('open_job') }}"]')?.click();
            @endif

            document.getElementById('qr-open')?.addEventListener('click', () => document.getElementById('qr-dialog').showModal());

            // Search customer jobs by folio, phone or name; re-applied after every refresh.
            const search = document.getElementById('ready-search');
            const noMatch = document.getElementById('no-match');
            const applySearch = () => {
                const term = search.value.trim().toLowerCase().replace(/[\s#-]/g, '');
                const cards = ready.querySelectorAll('.ready-card');
                let shown = 0;
                cards.forEach((card) => {
                    const haystack = card.dataset.search.replace(/[\s#-]/g, '');
                    const match = term === '' || haystack.includes(term);
                    card.hidden = !match;
                    if (match) shown++;
                });
                noMatch.hidden = term === '' || shown > 0 || cards.length === 0;
                document.getElementById('ready-count').textContent = `${cards.length} esperando`;
            };
            search.addEventListener('input', applySearch);

            // A printer that stops working shows a red banner and beeps once.
            const alerts = document.getElementById('printer-alerts');
            const alertKeys = () => new Set([...alerts.querySelectorAll('[data-alert-key]')].map((el) => el.dataset.alertKey));
            let shownAlerts = alertKeys();
            const beep = () => {
                try {
                    const audio = new (window.AudioContext || window.webkitAudioContext)();
                    [0, 0.35, 0.7].forEach((start) => {
                        const tone = audio.createOscillator();
                        const gain = audio.createGain();
                        tone.frequency.value = 880;
                        gain.gain.value = 0.2;
                        tone.connect(gain).connect(audio.destination);
                        tone.start(audio.currentTime + start);
                        tone.stop(audio.currentTime + start + 0.2);
                    });
                } catch (_) {
                    // No sound before the first click on the page: the banner is still there.
                }
            };
            const showAlerts = (html) => {
                alerts.innerHTML = html;
                const keys = alertKeys();
                if ([...keys].some((key) => !shownAlerts.has(key))) beep();
                shownAlerts = keys;
            };

            // Refresh both lists so new customer jobs and status changes show up live.
            const recent = document.getElementById('recent');
            setInterval(async () => {
                if (document.hidden || document.querySelector('dialog[open]')) return;
                try {
                    const response = await fetch(@json(route('operator.print-jobs.list')), { headers: { Accept: 'application/json' } });
                    // Session expired: reload so the login page shows instead.
                    if (response.redirected || response.status === 401) return location.reload();
                    if (!response.ok) return;
                    const html = await response.json();
                    showAlerts(html.alerts);
                    ready.innerHTML = html.ready;
                    recent.innerHTML = html.recent;
                    applySearch();
                } catch (_) {
                    // Network hiccup: try again on the next tick.
                }
            }, 4000);
        })();
    </script>
@endpush
