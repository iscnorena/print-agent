@extends('layouts.app')

@section('title', $editing->exists ? 'Configuración' : 'Nuevo negocio')

@section('header')
    @include('partials.staff-header', ['active' => 'admin'])
@endsection

@push('styles')
    <style>
        .swatches { display: flex; flex-wrap: wrap; gap: 10px; }
        .swatch { position: relative; }
        .swatch input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
        .swatch span { display: block; width: 44px; height: 44px; border-radius: 999px; border: 3px solid #FFFFFF; box-shadow: 0 0 0 2px var(--line); cursor: pointer; }
        .swatch input:checked + span { box-shadow: 0 0 0 2px var(--ink); }
        .swatch input:focus-visible + span { outline: 3px solid var(--accent-line); outline-offset: 3px; }
        .preview { background: var(--bg); border: 1px solid var(--line); border-radius: 20px; padding: 14px; }
        .preview-screen { background: #FFFFFF; border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
        .hours-grid { display: grid; gap: 6px; margin-top: 10px; }
        .hours-row { display: grid; grid-template-columns: 92px minmax(0, 1fr) auto minmax(0, 1fr) auto; align-items: center; gap: 8px; }
        .hours-row .input { padding-block: 8px; min-width: 0; }
        .hours-day { font-weight: 700; }
        .hours-to { color: var(--muted); }
        .hours-closed { font-size: 14px; white-space: nowrap; }
        .hours-row[data-closed="1"] .input { opacity: .45; }
        .hours-row[data-closed="1"] .hours-day { color: var(--muted); }
        @media (max-width: 480px) {
            .hours-grid { gap: 14px; }
            .hours-row { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); row-gap: 6px; }
            .hours-day { grid-column: 1; }
            .hours-closed { grid-column: 2; grid-row: 1; justify-self: end; }
            .hours-to { display: none; }
            .hours-row .input { padding-inline: 10px; font-size: 15px; }
        }
    </style>
@endpush

@section('content')
    @php
        $palette = ['#C8157A' => 'Rosa fiusha', '#2457D6' => 'Azul', '#0F766E' => 'Verde azulado', '#6D28D9' => 'Morado', '#C2410C' => 'Naranja', '#141821' => 'Negro'];
        $color = old('primary_color', $editing->primary_color);
    @endphp
    <main class="container stack" style="gap: 20px;">
        <div class="row" style="gap: 12px;">
            <a href="{{ route('admin.businesses.index') }}" class="link-btn" style="padding-left: 0;">← Negocios</a>
        </div>
        <div class="row" style="gap: 12px;">
            <h1>{{ $editing->exists ? 'Configuración de '.$editing->name : 'Nuevo negocio' }}</h1>
            <span class="badge">Solo superadmin</span>
        </div>

        <form method="POST" action="{{ $editing->exists ? route('admin.businesses.update', $editing) : route('admin.businesses.store') }}" class="split" data-once>
            @csrf
            @if ($editing->exists) @method('PUT') @endif

            <section class="card split-main stack" style="padding: 24px; gap: 22px;">
                <div class="stack" style="gap: 2px;">
                    <h2 style="font-size: 18px;">Imagen del negocio</h2>
                    <p class="hint" style="font-size: 14px;">Se usa en todas sus páginas: la de clientes, el mostrador y la de entrada.</p>
                </div>

                <div class="field" style="max-width: 420px;">
                    <label for="name">Nombre del negocio</label>
                    <input id="name" class="input" type="text" name="name" value="{{ old('name', $editing->name) }}" maxlength="60" required>
                    @error('name') <div class="error">{{ $message }}</div> @enderror
                </div>

                <fieldset class="field" style="border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 10px;">Color principal</legend>
                    <div class="swatches">
                        @foreach ($palette as $hex => $label)
                            <label class="swatch">
                                <input type="radio" name="swatch" value="{{ $hex }}" aria-label="{{ $label }}" @checked(strtoupper($color) === $hex)>
                                <span style="background: {{ $hex }};"></span>
                            </label>
                        @endforeach
                    </div>
                    <div class="row" style="gap: 10px; margin-top: 10px;">
                        <label for="primary_color" style="font-size: 13px; font-weight: 600; color: var(--ink-2);">Otro color</label>
                        <input id="primary_color" class="input" type="text" name="primary_color" value="{{ $color }}" maxlength="7" required style="width: 120px; min-height: 44px; font-variant-numeric: tabular-nums;" pattern="#[0-9A-Fa-f]{6}">
                        <input type="color" value="{{ $color }}" aria-label="Elegir color" id="color-picker" style="width: 44px; height: 44px; padding: 0; border: 1px solid var(--field); border-radius: 10px; background: none; cursor: pointer;">
                    </div>
                    @error('primary_color') <div class="error">{{ $message }}</div> @enderror
                    <div id="contrast-warning" class="alert alert-warn" style="margin-top: 10px; font-size: 14px;" @if (\App\Models\Business::contrastWithWhite($color) >= \App\Models\Business::MIN_BUTTON_CONTRAST) hidden @endif>
                        Con este color el texto blanco de los botones se lee mal. Elige un tono más oscuro.
                    </div>
                </fieldset>

                <div class="stack" style="gap: 2px; padding-top: 6px; border-top: 1px solid var(--line-soft);">
                    <h2 style="font-size: 18px;">Dirección</h2>
                    <p class="hint" style="font-size: 14px;">Donde los clientes del negocio suben sus archivos.</p>
                </div>

                <div class="field" style="max-width: 520px;">
                    <label for="subdomain">Subdominio</label>
                    <div class="input-group">
                        <input id="subdomain" class="input" type="text" name="subdomain" value="{{ old('subdomain', $editing->subdomain) }}" maxlength="63" required autocapitalize="off" spellcheck="false" placeholder="gabbana">
                        <span class="addon">.{{ config('printing.base_domain') }}</span>
                    </div>
                    <span class="hint">Solo minúsculas, números y guiones.</span>
                    @error('subdomain') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;">
                    <label for="custom_domain">Dominio propio <span class="hint">(opcional)</span></label>
                    <input id="custom_domain" class="input" type="text" name="custom_domain" value="{{ old('custom_domain', $editing->custom_domain) }}" autocapitalize="off" spellcheck="false" placeholder="papeleria.com.mx">
                    <span class="hint">Si el negocio tiene su propio dominio, o para probar con ngrok.</span>
                    @error('custom_domain') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;">
                    <label for="whatsapp_phone_number_id">WhatsApp: identificador del número <span class="hint">(opcional)</span></label>
                    <input id="whatsapp_phone_number_id" class="input" type="text" name="whatsapp_phone_number_id" value="{{ old('whatsapp_phone_number_id', $editing->whatsapp_phone_number_id) }}" inputmode="numeric" autocomplete="off" spellcheck="false" placeholder="123456789012345">
                    <span class="hint">En Meta → WhatsApp → Configuración de la API, el "Identificador del número de teléfono" del número de este negocio. Sin él, el bot no le contesta.</span>
                    @error('whatsapp_phone_number_id') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;">
                    <label for="bot_whatsapp">WhatsApp del bot <span class="hint">(opcional)</span></label>
                    <input id="bot_whatsapp" class="input" type="tel" name="bot_whatsapp" value="{{ old('bot_whatsapp', $editing->bot_whatsapp) }}" inputmode="tel" autocomplete="off" placeholder="741 137 0495">
                    <span class="hint">Sale con un código QR al pie de lo que hace el bot (sopas de letras, crucigramas, monografías y hojas de imágenes buscadas), nunca en los archivos del cliente. Si lo dejas vacío, solo sale el nombre del negocio.</span>
                    @error('bot_whatsapp') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;">
                    <label for="human_whatsapp">WhatsApp para atención personal <span class="hint">(opcional)</span></label>
                    <input id="human_whatsapp" class="input" type="tel" name="human_whatsapp" value="{{ old('human_whatsapp', $editing->human_whatsapp) }}" inputmode="tel" autocomplete="off" placeholder="741 137 0495">
                    <span class="hint">Cuando un cliente quiere algo que no es imprimir (comprar mercancía, un trabajo especial), el bot le manda la liga para escribirle a este número. Si lo dejas vacío, el bot no ofrece hablar con una persona.</span>
                    @error('human_whatsapp') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;">
                    <label for="watermark_text">Marca de agua de la vista previa <span class="hint">(opcional)</span></label>
                    <input id="watermark_text" class="input" type="text" name="watermark_text" value="{{ old('watermark_text', $editing->watermark_text) }}" maxlength="40" autocomplete="off" placeholder="{{ $editing->name ?: 'Papelería Gabbana' }}">
                    <span class="hint">Sale debajo de "VISTA PREVIA" en la imagen que el bot manda antes de confirmar. Si lo dejas vacío, usa el nombre del negocio.</span>
                    @error('watermark_text') <div class="error">{{ $message }}</div> @enderror
                </div>

                @php $hours = $editing->openingHours()->toArray(); @endphp
                <fieldset class="field hours" style="max-width: 520px; border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 4px;">Horario</legend>
                    <span class="hint">El bot lo dice cuando preguntan y avisa fuera de horario que el pedido queda guardado. Las alertas de impresora solo llegan en este horario.</span>
                    <div class="hours-grid">
                        @foreach (\App\Support\OpeningHours::DAY_NAMES as $day => $dayName)
                            @php $closed = (bool) old("hours.{$day}.closed", $hours[$day] === null); @endphp
                            <div class="hours-row" data-closed="{{ $closed ? '1' : '0' }}">
                                <span class="hours-day">{{ ucfirst($dayName) }}</span>
                                <input class="input" type="time" name="hours[{{ $day }}][open]" value="{{ old("hours.{$day}.open", $hours[$day][0] ?? '09:00') }}" aria-label="{{ ucfirst($dayName) }}: abre" @disabled($closed)>
                                <span class="hours-to" aria-hidden="true">a</span>
                                <input class="input" type="time" name="hours[{{ $day }}][close]" value="{{ old("hours.{$day}.close", $hours[$day][1] ?? '18:00') }}" aria-label="{{ ucfirst($dayName) }}: cierra" @disabled($closed)>
                                <label class="check hours-closed"><input type="checkbox" name="hours[{{ $day }}][closed]" value="1" @checked($closed)> Cerrado</label>
                            </div>
                            @error("opening_hours.{$day}") <div class="error">{{ $message }}</div> @enderror
                            @error("opening_hours.{$day}.*") <div class="error">{{ $message }}</div> @enderror
                        @endforeach
                    </div>
                </fieldset>

                <div class="field" style="max-width: 520px;">
                    <label for="file_retention_days">Días para borrar los archivos de los clientes</label>
                    <input id="file_retention_days" class="input" type="number" name="file_retention_days" value="{{ old('file_retention_days', $editing->file_retention_days ?? 7) }}" min="1" max="365" required style="width: 120px;">
                    <span class="hint">Después de confirmar un pedido, sus archivos se guardan estos días (para reimprimir o descargar) y luego se borran. Los datos del pedido se quedan para las estadísticas.</span>
                    @error('file_retention_days') <div class="error">{{ $message }}</div> @enderror
                </div>

                <fieldset class="field" style="max-width: 520px; border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 4px;">Tareas y actividades del bot</legend>
                    <span class="hint">Lo que el bot de WhatsApp ofrece además de imprimir. Si apagas todas, el botón «Tareas y actividades» ya no sale en el saludo.</span>
                    <input type="hidden" name="activities_shown" value="1">
                    @php $disabled = old('activities_shown') ? array_diff(array_keys(\App\Models\Business::ACTIVITIES), (array) old('activities', [])) : ($editing->disabled_activities ?? []); @endphp
                    <div class="stack" style="gap: 8px; margin-top: 10px;">
                        @foreach (\App\Models\Business::ACTIVITIES as $key => $label)
                            <label class="check"><input type="checkbox" name="activities[]" value="{{ $key }}" @checked(! in_array($key, $disabled, true))> {{ $label }}</label>
                        @endforeach
                    </div>
                    @error('disabled_activities.*') <div class="error">{{ $message }}</div> @enderror
                </fieldset>

                <label class="check">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editing->is_active))>
                    Negocio activo <span class="hint">(si lo desactivas, sus páginas dejan de abrir)</span>
                </label>

                <div class="row" style="gap: 10px; padding-top: 6px; border-top: 1px solid var(--line-soft);">
                    <button type="submit" class="btn btn-dark">{{ $editing->exists ? 'Guardar cambios' : 'Crear negocio' }}</button>
                    <a href="{{ route('admin.businesses.index') }}" class="btn btn-ghost">Cancelar</a>
                </div>
            </section>

            <aside class="split-side stack" style="gap: 10px;">
                <span class="eyebrow">Así lo verán sus clientes</span>
                <div class="preview" id="preview" style="--accent: {{ $color }};">
                    <div class="preview-screen">
                        <div class="row" style="gap: 10px; padding: 12px 14px; border-bottom: 1px solid var(--line); flex-wrap: nowrap;">
                            <span class="brand-mark" style="width: 32px; height: 32px; border-radius: 8px;">@include('partials.printer-icon')</span>
                            <span class="brand-name"><strong style="font-size: 14px;" id="preview-name">{{ old('name', $editing->name) ?: 'Nombre del negocio' }}</strong><span style="font-size: 12px;">Impresiones</span></span>
                        </div>
                        <div class="stack" style="padding: 16px 14px; gap: 12px;">
                            <span style="font-size: 18px; font-weight: 800; line-height: 1.25;">Envía tu archivo para imprimir</span>
                            <span class="btn" style="min-height: 46px; pointer-events: none;">Enviar archivo</span>
                            <span class="hint" style="text-align: center;">Tu folio es <strong style="color: var(--accent);">#125-4521</strong></span>
                        </div>
                    </div>
                </div>
            </aside>
        </form>
    </main>
@endsection

@push('scripts')
    @include('partials.form-scripts')
    <script>
        (() => {
            const hex = document.getElementById('primary_color');
            const picker = document.getElementById('color-picker');
            const preview = document.getElementById('preview');
            const warning = document.getElementById('contrast-warning');
            const minContrast = @json(\App\Models\Business::MIN_BUTTON_CONTRAST);

            // Same WCAG formula as Business::contrastWithWhite().
            const contrastWithWhite = (value) => {
                const [r, g, b] = [1, 3, 5].map((i) => {
                    const c = parseInt(value.slice(i, i + 2), 16) / 255;
                    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
                });
                return 1.05 / (0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05);
            };

            const apply = (value) => {
                if (!/^#[0-9a-f]{6}$/i.test(value)) return;
                preview.style.setProperty('--accent', value);
                picker.value = value.toLowerCase();
                warning.hidden = contrastWithWhite(value) >= minContrast;
                document.querySelectorAll('input[name=swatch]').forEach((radio) => {
                    radio.checked = radio.value.toLowerCase() === value.toLowerCase();
                });
            };

            hex.addEventListener('input', () => apply(hex.value.trim()));
            picker.addEventListener('input', () => { hex.value = picker.value.toUpperCase(); apply(hex.value); });
            document.querySelectorAll('input[name=swatch]').forEach((radio) => {
                radio.addEventListener('change', () => { hex.value = radio.value; apply(radio.value); });
            });

            // "Cerrado" turns that day's times off (disabled fields are not sent).
            document.querySelectorAll('.hours-row').forEach((row) => {
                const box = row.querySelector('input[type=checkbox]');
                box.addEventListener('change', () => {
                    row.dataset.closed = box.checked ? '1' : '0';
                    row.querySelectorAll('input[type=time]').forEach((input) => { input.disabled = box.checked; });
                });
            });

            const name = document.getElementById('name');
            name.addEventListener('input', () => {
                document.getElementById('preview-name').textContent = name.value.trim() || 'Nombre del negocio';
            });
        })();
    </script>
@endpush
