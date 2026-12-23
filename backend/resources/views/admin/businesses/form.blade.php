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
        .plans { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; }
        .plan { position: relative; display: flex; flex-direction: column; gap: 4px; padding: 14px 16px; border: 1px solid var(--line); border-radius: var(--radius); cursor: pointer; }
        .plan input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
        .plan:has(input:checked) { border-color: var(--ink); box-shadow: 0 0 0 1px var(--ink); }
        .plan:has(input:focus-visible) { outline: 3px solid var(--accent-line); outline-offset: 2px; }
        .plan strong { font-size: 15px; }
        .plan span { font-size: 13px; color: var(--ink-2); line-height: 1.4; }
        [data-own-bot][hidden] { display: none; }
        .pw-rule { display: flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--muted); }
        .pw-rule::before { content: ""; width: 14px; height: 14px; border-radius: 999px; border: 2px solid currentColor; flex-shrink: 0; box-sizing: border-box; }
        .pw-rule[data-met="1"] { color: var(--ok); }
        .pw-rule[data-met="1"]::before { content: "✓"; border: 0; background: var(--ok); color: #FFFFFF; font-size: 10px; line-height: 14px; text-align: center; }
        .pw-rule[data-missing="1"] { color: var(--error); }
        .hours-grid { display: grid; gap: 6px; margin-top: 10px; }
        .module-level { display: grid; grid-template-columns: minmax(0, 1fr) 190px; align-items: center; gap: 4px 12px; }
        .module-level label { margin: 0; }
        .module-level .input { padding-block: 8px; min-width: 0; }
        .module-level .error { grid-column: 1 / -1; }
        .testers .muted { display: inline-block; white-space: nowrap; }
        @media (max-width: 480px) {
            .module-level { grid-template-columns: minmax(0, 1fr); }
        }
        .testers { list-style: none; padding: 0; margin: 0; }
        .testers li { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding-block: 4px; }
        .testers li + li { border-top: 1px solid var(--line-soft); }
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

        @if (session('status'))
            <div class="alert alert-ok" role="status">{{ session('status') }}</div>
        @endif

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

                @php
                    $plan = old('plan', $editing->planEnum()->value);
                    $hostId = (string) old('host_business_id', $editing->host_business_id);
                @endphp
                <fieldset class="field" style="border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 10px;">Plan</legend>
                    <div class="plans">
                        <label class="plan">
                            <input type="radio" name="plan" value="package" @checked($plan === 'package')>
                            <strong>Paquete</strong>
                            <span>Su propia dirección web, y su nombre y su QR en todo lo que hace el bot.</span>
                        </label>
                        <label class="plan">
                            <input type="radio" name="plan" value="support" @checked($plan === 'support')>
                            <strong>Apoyo</strong>
                            <span>Vive dentro de la papelería que lo atiende. En lo que hace el bot solo dice «Papelería».</span>
                        </label>
                    </div>
                    @error('plan') <div class="error">{{ $message }}</div> @enderror
                </fieldset>

                <div class="field" style="max-width: 520px;">
                    <label for="host_business_id">¿Qué bot atiende a sus clientes?</label>
                    <select id="host_business_id" class="input" name="host_business_id">
                        <option value="" @selected($hostId === '')>Su propio número de WhatsApp</option>
                        @foreach ($hosts as $host)
                            <option value="{{ $host->id }}" @selected($hostId === (string) $host->id)>El de {{ $host->name }}</option>
                        @endforeach
                    </select>
                    <span class="hint">Con el bot de otra papelería, sus clientes le escriben a ese número, el bot no les dice precio y el pedido llega a su mostrador para que le ponga precio. En Apoyo es obligatorio.</span>
                    @error('host_business_id') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;">
                    <label for="address">Dirección del local <span class="hint">(opcional)</span></label>
                    <input id="address" class="input" type="text" name="address" value="{{ old('address', $editing->address) }}" maxlength="160" autocomplete="off" placeholder="Av. Juárez 12, Centro">
                    <span class="hint">El bot se la dice al cliente para que pase a recoger.</span>
                    @error('address') <div class="error">{{ $message }}</div> @enderror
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
                    <span class="hint">Solo minúsculas, números y guiones. En Apoyo es su código: va en su QR y será su dirección si contrata un paquete.</span>
                    @error('subdomain') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;">
                    <label for="custom_domain">Dominio propio <span class="hint">(opcional)</span></label>
                    <input id="custom_domain" class="input" type="text" name="custom_domain" value="{{ old('custom_domain', $editing->custom_domain) }}" autocapitalize="off" spellcheck="false" placeholder="papeleria.com.mx">
                    <span class="hint">Si el negocio tiene su propio dominio, o para probar con ngrok.</span>
                    @error('custom_domain') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;" data-own-bot @if ($hostId !== '') hidden @endif>
                    <label for="whatsapp_phone_number_id">WhatsApp: identificador del número <span class="hint">(opcional)</span></label>
                    <input id="whatsapp_phone_number_id" class="input" type="text" name="whatsapp_phone_number_id" value="{{ old('whatsapp_phone_number_id', $editing->whatsapp_phone_number_id) }}" inputmode="numeric" autocomplete="off" spellcheck="false" placeholder="123456789012345">
                    <span class="hint">En Meta → WhatsApp → Configuración de la API, el "Identificador del número de teléfono" del número de este negocio. Sin él, el bot no le contesta.</span>
                    @error('whatsapp_phone_number_id') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;" data-own-bot @if ($hostId !== '') hidden @endif>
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
                    <label for="bot_name">Nombre del bot <span class="hint">(opcional)</span></label>
                    <input id="bot_name" class="input" type="text" name="bot_name" value="{{ old('bot_name', $editing->bot_name) }}" maxlength="30" autocomplete="off" placeholder="Gabbana Bot">
                    <span class="hint">Así se presenta en el saludo: "soy Gabbana Bot, el asistente de {{ $editing->name ?: 'Papelería Gabbana' }}". Las papelerías de Apoyo no lo usan.</span>
                    @error('bot_name') <div class="error">{{ $message }}</div> @enderror
                </div>

                <div class="field" style="max-width: 520px;">
                    <label for="sticker_set">Stickers en el chat</label>
                    <select id="sticker_set" class="input" name="sticker_set">
                        <option value="">Sin stickers</option>
                        @foreach (\App\Services\Bot\Stickers::SETS as $set => $setName)
                            <option value="{{ $set }}" @selected(old('sticker_set', $editing->sticker_set) === $set)>{{ $setName }}</option>
                        @endforeach
                    </select>
                    <span class="hint">El bot manda uno al confirmar un pedido, al recibir un pago, al terminar de imprimir y cuando le dan las gracias.</span>
                    @error('sticker_set') <div class="error">{{ $message }}</div> @enderror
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

                <div class="field" style="max-width: 520px;">
                    @php $access = old('bot_access', $editing->guests_only ? 'guests' : 'all'); @endphp
                    <label for="bot_access">¿Quién puede usar el bot?</label>
                    <select id="bot_access" class="input" name="bot_access">
                        <option value="all" @selected($access === 'all')>Todos</option>
                        <option value="guests" @selected($access === 'guests')>Solo invitados con código</option>
                    </select>
                    <span class="hint">Los invitados se registran en el mostrador, en la pestaña Invitados, y entran con su código. Si el bot de otro negocio atiende a esta papelería, cuenta lo que elijas en ese negocio.</span>
                </div>

                <fieldset class="field" style="max-width: 520px; border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 4px;">Tareas y actividades del bot</legend>
                    <span class="hint">Lo que el bot de WhatsApp ofrece además de imprimir, y a quién. «Solo betatesters» lo ofrece nada más a los números de la lista de abajo; a los demás, como si no existiera.</span>
                    <div class="stack" style="gap: 8px; margin-top: 10px;">
                        @foreach (\App\Models\Business::ACTIVITIES as $key => $label)
                            @include('admin.businesses.module-level', ['module' => $key, 'label' => $label])
                        @endforeach
                    </div>
                </fieldset>

                <fieldset class="field" style="max-width: 520px; border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 4px;">Datos para transferencia</legend>
                    <span class="hint">El bot se los da a quien pida una traducción o un logo animado. Déjalos vacíos para no ofrecer transferencias. Si el bot de otro negocio atiende a esta papelería, se usan los de ese negocio.</span>
                    <label for="transfer_bank" style="margin-top: 10px;">Banco</label>
                    <input id="transfer_bank" class="input" name="transfer_bank" value="{{ old('transfer_bank', $editing->transfer_bank) }}" autocomplete="off" maxlength="40">
                    @error('transfer_bank') <div class="error">{{ $message }}</div> @enderror
                    <label for="transfer_clabe" style="margin-top: 10px;">CLABE</label>
                    <input id="transfer_clabe" class="input" name="transfer_clabe" value="{{ old('transfer_clabe', $editing->transfer_clabe) }}" autocomplete="off" inputmode="numeric" maxlength="24" placeholder="18 dígitos">
                    @error('transfer_clabe') <div class="error">{{ $message }}</div> @enderror
                    <label for="transfer_holder" style="margin-top: 10px;">A nombre de</label>
                    <input id="transfer_holder" class="input" name="transfer_holder" value="{{ old('transfer_holder', $editing->transfer_holder) }}" autocomplete="off" maxlength="80">
                    @error('transfer_holder') <div class="error">{{ $message }}</div> @enderror
                </fieldset>

                <fieldset class="field" style="max-width: 520px; border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 4px;">Traducción del inglés al español</legend>
                    <span class="hint">Se pide por el bot o en la pestaña Traducciones del mostrador. Si el bot de otro negocio atiende a esta papelería, ese negocio traduce y cobra con su precio, y aquí solo se imprime; los dos deben tenerla encendida.</span>
                    <div style="margin-top: 10px;">@include('admin.businesses.module-level', ['module' => \App\Models\Business::MODULE_TRANSLATION, 'label' => 'Quién puede pedir traducciones'])</div>
                    <label for="price_translation" style="margin-top: 10px;">Precio por página</label>
                    <input id="price_translation" class="input" type="number" name="price_translation" value="{{ old('price_translation', (float) ($editing->price_translation ?? 1)) }}" min="0.5" max="1000" step="0.5" required style="width: 120px;">
                    @error('price_translation') <div class="error">{{ $message }}</div> @enderror
                </fieldset>

                <fieldset class="field" style="max-width: 520px; border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 4px;">Logos animados</legend>
                    <span class="hint">El cliente manda su logo al bot y recibe gratis una muestra con marca de agua. Al pagar le llegan el video cuadrado y el vertical. Si el bot de otro negocio atiende a esta papelería, ese negocio cobra con su precio; los dos deben tenerla encendida.</span>
                    <div style="margin-top: 10px;">@include('admin.businesses.module-level', ['module' => \App\Models\Business::MODULE_LOGO, 'label' => 'Quién puede pedir logos animados'])</div>
                    <label for="price_logo" style="margin-top: 10px;">Precio por logo</label>
                    <input id="price_logo" class="input" type="number" name="price_logo" value="{{ old('price_logo', (float) ($editing->price_logo ?? 500)) }}" min="10" max="10000" step="0.5" required style="width: 120px;">
                    @error('price_logo') <div class="error">{{ $message }}</div> @enderror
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

        @if ($editing->exists)
            <section id="testers" class="card stack" style="padding: 24px; gap: 16px; max-width: 760px;" aria-labelledby="testers-title">
                <div class="stack" style="gap: 2px;">
                    <h2 id="testers-title" style="font-size: 18px;">Betatesters</h2>
                    <p class="hint" style="font-size: 14px;">El bot les ofrece también lo que está en «Solo betatesters», y lo pagan como cualquier cliente. Los cambios de esta lista cuentan desde su siguiente mensaje.{{ $editing->isHosted() ? ' También cuentan los de '.$editing->host?->name.', que atiende a esta papelería con su bot.' : '' }}</p>
                </div>
                @if ($testers->isNotEmpty())
                    <ul class="testers">
                        @foreach ($testers as $tester)
                            <li>
                                <span><strong>{{ $tester->name }}</strong> <span class="muted">{{ $tester->formattedPhone() }}</span></span>
                                <form method="POST" action="{{ route('admin.businesses.testers.destroy', [$editing, $tester]) }}" data-once>
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-ghost" aria-label="Quitar a {{ $tester->name }}">Quitar</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="muted">Todavía no hay nadie en la lista. Lo que está en «Solo betatesters» no lo ve nadie.</p>
                @endif
                <form method="POST" action="{{ route('admin.businesses.testers.store', $editing) }}" class="stack" style="gap: 12px; padding-top: 12px; border-top: 1px solid var(--line-soft);" data-once>
                    @csrf
                    <div class="row" style="gap: 12px; align-items: flex-start;">
                        <div class="field" style="flex: 1 1 200px;">
                            <label for="tester_name">Nombre</label>
                            <input id="tester_name" class="input" type="text" name="tester_name" value="{{ old('tester_name') }}" maxlength="60" required autocomplete="off">
                            @error('tester_name', 'tester') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field" style="flex: 1 1 200px;">
                            <label for="tester_phone">WhatsApp a 10 dígitos</label>
                            <input id="tester_phone" class="input" type="tel" name="tester_phone" value="{{ old('tester_phone') }}" maxlength="20" required autocomplete="off" inputmode="tel">
                            @error('tester_phone', 'tester') <div class="error">{{ $message }}</div> @enderror
                        </div>
                    </div>
                    <div><button type="submit" class="btn btn-dark">Agregar betatester</button></div>
                </form>
            </section>

            <section class="card stack" style="padding: 24px; gap: 16px; max-width: 760px;" aria-labelledby="users-title">
                <div class="stack" style="gap: 2px;">
                    <h2 id="users-title" style="font-size: 18px;">Cuentas del mostrador</h2>
                    <p class="hint" style="font-size: 14px;">Entran en <a href="{{ $editing->url('/print') }}" target="_blank" rel="noopener">{{ $editing->url('/print') }}</a> con su correo y su contraseña.</p>
                </div>
                @if ($users->isNotEmpty())
                    <ul class="stack" style="gap: 6px; list-style: none; padding: 0; margin: 0;">
                        @foreach ($users as $user)
                            <li><strong>{{ $user->name }}</strong> <span class="muted">· {{ $user->email }}{{ $user->isCashier() ? ', cajera' : '' }}</span></li>
                        @endforeach
                    </ul>
                @else
                    <p class="muted">Todavía no tiene cuentas.</p>
                @endif
                <form id="user-form" method="POST" action="{{ route('admin.businesses.users.store', $editing) }}" class="stack" style="gap: 12px; padding-top: 12px; border-top: 1px solid var(--line-soft);" data-once>
                    @csrf
                    <div class="row" style="gap: 12px; align-items: flex-start;">
                        <div class="field" style="flex: 1 1 200px;">
                            <label for="user_name">Nombre</label>
                            <input id="user_name" class="input" type="text" name="user_name" value="{{ old('user_name') }}" maxlength="60" required autocomplete="off">
                            @error('user_name', 'user') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field" style="flex: 1 1 220px;">
                            <label for="user_email">Correo</label>
                            <input id="user_email" class="input" type="email" name="user_email" value="{{ old('user_email') }}" required autocomplete="off" autocapitalize="off" spellcheck="false">
                            @error('user_email', 'user') <div class="error">{{ $message }}</div> @enderror
                        </div>
                        <div class="field" style="flex: 1 1 180px;">
                            <label for="user_password">Contraseña</label>
                            <input id="user_password" class="input" type="password" name="user_password" minlength="8" required autocomplete="new-password" aria-describedby="user_password_rule">
                            <span class="pw-rule" id="user_password_rule" data-met="0" aria-live="polite">Mínimo 8 caracteres</span>
                            @error('user_password', 'user') <div class="error">{{ $message }}</div> @enderror
                        </div>
                    </div>
                    <div><button type="submit" class="btn btn-dark">Crear cuenta</button></div>
                </form>
            </section>
        @endif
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

            // The new account's password: what it still needs, as it is typed.
            const password = document.getElementById('user_password');
            if (password) {
                const rule = document.getElementById('user_password_rule');
                const update = () => {
                    const length = password.value.length;
                    const met = length >= 8;
                    rule.dataset.met = met ? '1' : '0';
                    if (met) {
                        rule.dataset.missing = '0';
                        // The server's earlier complaint no longer applies.
                        password.parentElement.querySelectorAll('.error').forEach((error) => error.remove());
                    }
                    rule.textContent = met || length === 0
                        ? 'Mínimo 8 caracteres'
                        : (length === 7 ? 'Falta 1 de 8 caracteres' : `Faltan ${8 - length} de 8 caracteres`);
                };
                password.addEventListener('input', update);
                update();

                // The browser stops the form on a field that is not ready: say which and why, next to it.
                document.getElementById('user-form').addEventListener('invalid', (event) => {
                    const field = event.target;
                    if (field === password) {
                        rule.dataset.missing = '1';
                        if (password.value.length === 0) rule.textContent = 'Escribe una contraseña de 8 caracteres o más';
                        return;
                    }
                    let note = field.parentElement.querySelector('.js-invalid');
                    if (!note) {
                        note = document.createElement('div');
                        note.className = 'error js-invalid';
                        field.parentElement.append(note);
                        field.addEventListener('input', () => note.remove(), { once: true });
                    }
                    note.textContent = field.type === 'email' && field.value ? 'Escribe un correo válido, por ejemplo nombre@gmail.com.' : 'Llena este campo.';
                }, true);
            }

            // With another shop's bot, its own WhatsApp fields do not apply.
            const host = document.getElementById('host_business_id');
            host.addEventListener('change', () => {
                document.querySelectorAll('[data-own-bot]').forEach((field) => { field.hidden = host.value !== ''; });
            });

            const name = document.getElementById('name');
            name.addEventListener('input', () => {
                document.getElementById('preview-name').textContent = name.value.trim() || 'Nombre del negocio';
            });
        })();
    </script>
@endpush
