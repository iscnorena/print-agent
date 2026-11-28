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
        .search { display: flex; align-items: center; gap: 8px; min-height: 44px; padding: 0 12px; background: var(--surface); border: 1px solid var(--field); border-radius: var(--radius); width: 280px; max-width: 100%; }
        .search:focus-within { outline: 3px solid var(--accent-line); outline-offset: 2px; }
        .search input { flex-grow: 1; min-width: 0; border: 0; font: inherit; font-size: 15px; color: var(--ink); background: transparent; outline: none; }
        .count { font-size: 14px; font-weight: 700; color: var(--accent-ink); background: var(--accent-soft); padding: 2px 10px; border-radius: 999px; }
        .qr-box { display: flex; justify-content: center; padding: 12px; background: #FFFFFF; border: 1px solid var(--line); border-radius: 16px; }
        .qr-box img { width: 240px; height: 240px; }
        @media print {
            body > *:not(dialog) { display: none !important; }
            #qr-dialog { position: static; box-shadow: none; width: auto; }
            #qr-dialog .dialog-foot, #qr-dialog .icon-btn { display: none; }
        }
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

        <div class="split">
            <section class="split-main stack" style="gap: 14px;" aria-labelledby="ready-title">
                <div class="row" style="justify-content: space-between;">
                    <div class="row" style="gap: 10px;">
                        <h1 id="ready-title" style="font-size: 22px;">Por imprimir</h1>
                        <span class="count" id="ready-count">{{ $readyJobs->count() }} esperando</span>
                    </div>
                    <label class="search">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#5B6474" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                        <span class="sr-only">Buscar por folio, teléfono o nombre</span>
                        <input id="ready-search" type="search" placeholder="Folio o teléfono" autocomplete="off">
                    </label>
                </div>
                <div id="ready" class="stack" style="gap: 12px;">
                    @include('operator.print-jobs._ready')
                </div>
                <p id="no-match" class="card muted" style="text-align: center; padding: 20px;" hidden>Ningún trabajo coincide con la búsqueda.</p>
            </section>

            <aside class="split-side stack">
                <section class="card stack" style="gap: 14px;" aria-labelledby="direct-title">
                    <div class="stack" style="gap: 2px;">
                        <h2 id="direct-title">Imprimir ahora</h2>
                        <p class="hint">Sube un PDF y sale directo en la impresora.</p>
                    </div>
                    @if ($printers->isEmpty())
                        <div class="alert alert-warn">No hay impresoras activas en este negocio.</div>
                    @else
                        <form id="print-form" class="stack" style="gap: 14px;" method="POST" action="{{ route('operator.print-jobs.store') }}" enctype="multipart/form-data" data-once>
                            @csrf
                            @include('partials.dropzone', ['inputId' => 'direct-file', 'prompt' => 'Elegir PDF'])
                            @error('file') <div class="error">{{ $message }}</div> @enderror

                            @if ($printers->count() > 1)
                                <div class="field">
                                    <label for="printer_id">Impresora</label>
                                    <select id="printer_id" name="printer_id" class="input">
                                        @foreach ($printers as $printer)
                                            <option value="{{ $printer->id }}" data-color="{{ $printer->supports_color ? 1 : 0 }}" @selected(old('printer_id') == $printer->id)>{{ $printer->name }} — {{ $printer->isOnline() ? 'conectada' : 'sin conexión' }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @else
                                <input type="hidden" id="printer_id" name="printer_id" value="{{ $printers->first()->id }}" data-color="{{ $printers->first()->supports_color ? 1 : 0 }}">
                            @endif
                            @error('printer_id') <div class="error">{{ $message }}</div> @enderror

                            <div class="grid-2">
                                <div class="field">
                                    <label for="direct-copies" style="font-size: 13px;">Copias</label>
                                    <input id="direct-copies" class="input" type="number" name="copies" min="1" max="100" value="{{ old('copies', 1) }}" required>
                                </div>
                                <div class="field">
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

                <section class="card row" style="flex-wrap: nowrap; gap: 14px;">
                    <span style="width: 48px; height: 48px; border-radius: 12px; background: var(--accent-soft); display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="color: var(--accent);"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM18 18h3v3h-3z"/></svg>
                    </span>
                    <span class="stack" style="gap: 2px; flex-grow: 1;">
                        <strong style="font-size: 14px;">QR para clientes</strong>
                        <span class="hint">Imprímelo y pégalo en el mostrador</span>
                    </span>
                    <button type="button" class="link-btn" style="color: var(--accent); font-weight: 700;" id="qr-open">Ver</button>
                </section>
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
                    <span class="file-icon" aria-hidden="true" style="width: 36px; height: 44px;">PDF</span>
                    <span id="queue-file" class="file-name" style="font-size: 15px; flex-grow: 1;"></span>
                </div>
                <p class="hint">Esto pidió el cliente. Puedes ajustarlo antes de imprimir.</p>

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
                <button type="button" class="btn btn-ghost" data-close>Cancelar</button>
                <button type="submit" class="btn">@include('partials.printer-icon') Imprimir</button>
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
            <p class="hint">Sube tu PDF desde el celular y recógelo con tu folio.</p>
        </div>
        <div class="dialog-foot">
            <button type="button" class="btn btn-ghost" data-close>Cerrar</button>
            <button type="button" class="btn btn-dark" onclick="window.print()">Imprimir QR</button>
        </div>
    </dialog>
@endsection

@push('scripts')
    @include('partials.form-scripts')
    <script>
        (() => {
            // Color is only offered when the chosen printer supports it.
            const printer = document.getElementById('printer_id');
            const directColor = document.getElementById('direct-color');
            const syncColor = () => {
                const source = printer.tagName === 'SELECT' ? printer.selectedOptions[0] : printer;
                const supportsColor = source.dataset.color === '1';
                directColor.querySelector('option[value="1"]').disabled = !supportsColor;
                if (!supportsColor) directColor.value = '0';
            };
            if (printer && directColor) {
                printer.addEventListener('change', syncColor);
                syncColor();
            }

            document.querySelectorAll('dialog [data-close]').forEach((button) => {
                button.addEventListener('click', () => button.closest('dialog').close());
            });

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
                const duplex = data.duplex === 'simplex' ? 'simplex' : 'long';
                queueForm.querySelector(`input[name=duplex][value=${duplex}]`).checked = true;
                queueForm.querySelector(`input[name=color][value="${data.color}"]`).checked = true;
                queueDialog.showModal();
            });

            document.getElementById('qr-open').addEventListener('click', () => document.getElementById('qr-dialog').showModal());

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
