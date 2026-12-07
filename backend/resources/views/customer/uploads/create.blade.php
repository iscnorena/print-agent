@extends('layouts.app')

@section('title', 'Envía tu archivo')
@section('public', true)

@section('header')
    @include('partials.customer-header')
@endsection

@push('styles')
    <style>
        .steps { margin: 0; padding: 0; list-style: none; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
        .steps li { display: flex; flex-direction: column; gap: 6px; padding: 10px; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius); font-size: 13px; font-weight: 600; line-height: 1.3; }
        .steps b { width: 24px; height: 24px; border-radius: 999px; background: var(--accent-soft); color: var(--accent-ink); font-size: 13px; display: flex; align-items: center; justify-content: center; }
        .ticket { background: var(--surface); border: 1px solid var(--line); border-radius: 18px; overflow: hidden; }
        .ticket-top { padding: 22px 20px 18px; display: flex; flex-direction: column; align-items: center; gap: 4px; text-align: center; }
        .ticket-folio { font-size: 44px; font-weight: 800; letter-spacing: -0.01em; font-variant-numeric: tabular-nums; color: var(--accent); line-height: 1.15; word-break: break-all; }
        .ticket-rows { border-top: 2px dashed var(--line); padding: 16px 20px; display: flex; flex-direction: column; gap: 10px; }
        .ticket-rows div { display: flex; justify-content: space-between; gap: 12px; font-size: 14px; }
        .ticket-rows dt { color: var(--muted); }
        .ticket-rows dd { margin: 0; font-weight: 600; text-align: right; word-break: break-word; }
        .done-icon { width: 56px; height: 56px; border-radius: 999px; background: var(--ok-bg); display: flex; align-items: center; justify-content: center; margin: 0 auto; }
    </style>
@endpush

@section('content')
    <main class="container-narrow stack" style="gap: 20px;">
        @if ($submitted = session('submitted'))
            <div class="stack" style="gap: 12px; text-align: center;">
                <div class="done-icon">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#11713E" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 5 5L20 7"/></svg>
                </div>
                <h1>¡Recibimos tu archivo!</h1>
            </div>

            <section class="ticket" aria-label="Tu folio">
                <div class="ticket-top">
                    <span class="muted" style="font-size: 14px; font-weight: 600;">Tu folio es</span>
                    <span class="ticket-folio">#{{ $submitted['folio'] }}</span>
                    <span class="hint">Dilo en el mostrador al recoger</span>
                </div>
                <dl class="ticket-rows" style="margin: 0;">
                    <div><dt>Archivo</dt><dd>{{ $submitted['file'] }}</dd></div>
                    <div><dt>Páginas</dt><dd>{{ $submitted['pages'] === 1 ? '1 página' : $submitted['pages'].' páginas' }}</dd></div>
                    <div><dt>Impresión</dt><dd>{{ $submitted['options'] }}</dd></div>
                    <div><dt>Celular</dt><dd>{{ $submitted['phone'] }}</dd></div>
                    @if ($submitted['total'])
                        <div style="font-size: 16px;"><dt>Total</dt><dd>{{ $submitted['total'] }}</dd></div>
                    @endif
                </dl>
            </section>

            <div class="note">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink: 0; margin-top: 1px;"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/></svg>
                @if ($submitted['queued'])
                    <p>Ya estamos imprimiendo tu archivo. Pasa a recogerlo con tu folio.</p>
                @else
                    <p>Tu archivo está listo. Se imprime cuando pases a la papelería y pagues. Toma captura de esta pantalla.</p>
                @endif
            </div>

            @if ($submitted['blurry'])
                <div class="alert alert-warn">{{ $submitted['blurry'] === 1 ? 'Una foto tiene poca resolución y puede salir borrosa.' : $submitted['blurry'].' fotos tienen poca resolución y pueden salir borrosas.' }} Con más fotos por hoja se ven mejor.</div>
            @endif
            @if ($submitted['oficio'] && ! $submitted['queued'])
                <div class="alert alert-warn">Tu archivo es tamaño oficio: el precio es en papel oficio. Al recogerlo eliges: en papel oficio o, más chico y más barato, en hoja carta.</div>
            @endif
            @if ($submitted['converted'])
                <div class="alert alert-warn">Convertimos tu archivo a PDF y algo pudo moverse. En el mostrador puedes pedir que te lo muestren antes de imprimir.</div>
            @endif

            <a href="{{ route('customer.uploads.create') }}" class="btn btn-outline btn-block">Enviar otro archivo</a>
        @elseif ($location === null)
            <div class="card stack">
                <h1>Servicio no disponible</h1>
                <p class="muted">Por el momento no estamos recibiendo archivos por aquí. Intenta más tarde.</p>
            </div>
        @else
            <div class="stack" style="gap: 6px;">
                <h1 style="font-size: 26px;">Envía tu archivo para imprimir</h1>
                <p class="muted" style="font-size: 15px;">Lo dejamos listo y pagas al recogerlo.</p>
            </div>

            <ol class="steps">
                <li><b>1</b>Sube tu archivo o fotos</li>
                <li><b>2</b>Recibe tu folio</li>
                <li><b>3</b>Recoge y paga</li>
            </ol>

            <form id="upload-form" class="stack" style="gap: 20px;" method="POST" action="{{ route('customer.uploads.store') }}" enctype="multipart/form-data">
                @csrf

                <section class="card stack" style="gap: 18px;">
                    <div class="field">
                        <span class="label" id="file-label">Archivo o fotos</span>
                        @include('partials.dropzone', ['inputId' => 'file'])
                        @foreach (array_unique([...$errors->get('files'), ...array_merge(...array_values($errors->get('files.*')))]) as $message) <div class="error">{{ $message }}</div> @endforeach
                    </div>

                    <div class="field">
                        <label for="phone">Tu celular</label>
                        <div class="input-group">
                            <span class="addon">+52</span>
                            <input id="phone" class="input" type="tel" name="phone" value="{{ old('phone') }}" inputmode="numeric" autocomplete="tel-national" placeholder="744 123 4567" required>
                        </div>
                        <span class="hint">Los últimos 4 dígitos forman parte de tu folio.</span>
                        @error('phone') <div class="error">{{ $message }}</div> @enderror
                    </div>

                    <div class="field">
                        <label for="name">Tu nombre <span class="hint">(opcional)</span></label>
                        <input id="name" class="input" type="text" name="name" value="{{ old('name') }}" maxlength="60" autocomplete="given-name" placeholder="Ej. Ana">
                        @error('name') <div class="error">{{ $message }}</div> @enderror
                    </div>
                </section>

                <section class="card stack" style="gap: 18px;">
                    <h2 style="font-size: 16px;">Cómo lo imprimimos</h2>

                    <div class="row" style="justify-content: space-between;">
                        <span class="label" id="copies-label">Copias</span>
                        @include('partials.stepper', ['inputId' => 'copies', 'value' => old('copies', 1), 'labelledBy' => 'copies-label'])
                    </div>
                    @error('copies') <div class="error">{{ $message }}</div> @enderror

                    @if ($supportsDuplex)
                        <fieldset class="field" style="border: 0; padding: 0; margin: 0;">
                            <legend class="label" style="margin-bottom: 8px;">Caras</legend>
                            <div class="segmented">
                                <label><input type="radio" name="duplex" value="simplex" @checked(old('duplex', 'simplex') === 'simplex')><span>Una cara</span></label>
                                <label><input type="radio" name="duplex" value="long" @checked(old('duplex') === 'long')><span>Doble cara</span></label>
                            </div>
                            @error('duplex') <div class="error">{{ $message }}</div> @enderror
                        </fieldset>
                    @else
                        <input type="hidden" name="duplex" value="simplex">
                        @error('duplex') <div class="error">{{ $message }}</div> @enderror
                    @endif

                    @if ($supportsColor)
                        <fieldset class="field" style="border: 0; padding: 0; margin: 0;">
                            <legend class="label" style="margin-bottom: 8px;">Tinta</legend>
                            <div class="segmented">
                                <label><input type="radio" name="color" value="0" @checked(! old('color'))><span>Blanco y negro</span></label>
                                <label><input type="radio" name="color" value="1" @checked(old('color'))><span>Color</span></label>
                            </div>
                            @error('color') <div class="error">{{ $message }}</div> @enderror
                        </fieldset>
                    @endif

                    @include('partials.images-per-sheet', ['inputId' => 'images_per_sheet'])

                    <div class="field" data-documents-only>
                        <label for="page_range">Páginas</label>
                        <input id="page_range" class="input" type="text" name="page_range" value="{{ old('page_range') }}" placeholder="Todas · o escribe 1-3, 5" inputmode="numeric">
                        @error('page_range') <div class="error">{{ $message }}</div> @enderror
                    </div>
                </section>

                <div class="stack" style="gap: 12px;">
                    <button type="submit" class="btn btn-block">Enviar archivo</button>
                    <p class="hint" style="text-align: center; line-height: 1.5;">Usamos tu celular solo para identificar tu pedido. Tu archivo se borra después de unos días.</p>
                </div>
            </form>
        @endif
    </main>
@endsection

@push('scripts')
    @include('partials.form-scripts')
@endpush
