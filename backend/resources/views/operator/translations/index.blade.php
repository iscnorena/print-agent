@extends('layouts.app')

@section('title', 'Traducciones')

@section('header')
    @include('partials.staff-header', ['active' => 'translations'])
@endsection

@push('styles')
    <style>
        .tr-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px 24px; }
        .tr-month { text-align: right; }
        .tr-month strong { display: block; font-size: 26px; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1.1; }
        .tr-group { display: flex; flex-direction: column; gap: 12px; }
        .tr-group > h2 { font-size: 18px; }
        .tr-group > h2 span { color: var(--muted); font-weight: 600; }

        /* Each job is an open book: the English page on the left, the Spanish one on the right. */
        .tr { background: var(--surface); border: 1px solid var(--line); border-radius: 10px; overflow: hidden; scroll-margin-top: 80px; }
        .tr:target { border-color: var(--accent); }
        .tr-top { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px 16px; padding: 14px 18px; }
        .tr-top h3 { font-size: 17px; }
        .tr-top .tr-total { font-size: 20px; font-weight: 800; font-variant-numeric: tabular-nums; }
        .tr-who { width: 100%; color: var(--ink-2); font-size: 14px; overflow-wrap: anywhere; }
        .tr-due { font-weight: 700; color: var(--ink); }
        .tr-due.is-late { color: var(--error); }
        .tr-file { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); border-top: 1px solid var(--line-soft); }
        .tr-page { display: flex; flex-direction: column; align-items: flex-start; gap: 6px; padding: 12px 18px; min-width: 0; }
        .tr-page + .tr-page { border-left: 2px solid var(--line-soft); background: var(--subtle); }
        .tr-page > b { font-size: 13px; color: var(--muted); }
        .tr-page > span { font-size: 15px; overflow-wrap: anywhere; }
        .tr-page input[type=file] { max-width: 100%; font: inherit; font-size: 14px; min-height: 40px; }
        .tr-page input[type=file]::file-selector-button, #tr-files::file-selector-button { font: inherit; font-weight: 700; min-height: 40px; padding: 0 14px; margin-right: 10px; border: 1px solid var(--field); border-radius: 8px; background: var(--surface); color: var(--ink); cursor: pointer; }
        .tr-foot { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; padding: 12px 18px; border-top: 1px solid var(--line-soft); }
        .tr-foot form { margin: 0; }
        .tr-link { display: flex; flex: 1 1 260px; gap: 8px; min-width: 0; }
        .tr-link input { flex: 1; min-width: 0; font-size: 14px; }
        .tr-new { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .tr-new .wide { grid-column: 1 / -1; }
        @media (max-width: 640px) {
            .tr-month { text-align: left; }
            .tr-new { grid-template-columns: 1fr; }
            .tr-file { grid-template-columns: 1fr; }
            .tr-page + .tr-page { border-left: 0; border-top: 1px dashed var(--line); }
        }
    </style>
@endpush

@section('content')
    @php
        $money = fn (float|string $amount): string => \App\Services\Orders\OrderQuote::money((float) $amount);
        $when = fn ($at): string => \App\Services\Translations\TranslationDesk::when($at);
        $empty = collect($groups)->every(fn ($group) => $group->isEmpty());
    @endphp
    <main class="container stack" style="gap: 26px;">
        @if (session('status'))
            <div class="alert alert-ok" role="status">{{ session('status') }}</div>
        @endif

        <div class="tr-head">
            <div class="stack" style="gap: 4px;">
                <h1 style="font-size: 26px;">Traducciones</h1>
                <p class="muted">
                    Del inglés al español, {{ $money($pagePrice) }} por página.
                    @if (! $translates) Las traduce y las cobra {{ $business->sender()->name }}; aquí se imprimen. @endif
                </p>
            </div>
            @if ($translates)
                <p class="tr-month"><strong>{{ $money($monthTotal) }}</strong> <span class="hint">{{ $monthCount === 1 ? '1 pagada' : $monthCount.' pagadas' }} este mes</span>@if ($monthWays !== '') <span class="hint" style="display: block;">{{ $monthWays }}</span> @endif</p>
            @endif
        </div>

        @if ($empty)
            <div class="card" style="padding: 24px;">
                <h2 style="font-size: 18px;">Todavía no hay traducciones</h2>
                <p class="muted" style="margin-top: 6px;">Tus clientes las piden escribiendo <b>traducir</b> al bot. También puedes registrarlas aquí abajo.</p>
            </div>
        @endif

        @foreach ($groups as $title => $translations)
            @continue($translations->isEmpty())
            <section class="tr-group" aria-label="{{ $title }}">
                <h2>{{ $title }} <span>{{ $translations->count() }}</span></h2>
                @foreach ($translations as $translation)
                    @php
                        $status = $translation->status->value;
                        $mine = $translation->isProvider($business);
                        $kept = $translation->files_deleted_at === null;
                        $bag = "translation{$translation->id}";
                        $canUpload = $mine && $kept && in_array($status, ['in_progress', 'ready', 'delivered'], true);
                        $formId = "finish-{$translation->id}";
                        $customer = $translation->customer;
                    @endphp
                    <article class="tr" id="t{{ $translation->id }}">
                        <div class="tr-top">
                            <h3>{{ $translation->folio }}</h3>
                            <span class="tr-total">{{ $money($translation->total) }}</span>
                            <p class="tr-who">
                                {{ $customer->profile_name ?: 'Sin nombre' }}, {{ $customer->formattedPhone() ?? 'sin celular' }}.
                                {{ \App\Models\Translation::countPages($translation->pages()) }}.
                                @if ($translation->business_id !== $business->id) Se imprime en {{ $translation->business->name }}. @endif
                                @if ($translation->paid_at) Pagada {{ $translation->paidViaText() }}. @endif
                                @if ($status === 'in_progress')
                                    <span @class(['tr-due', 'is-late' => $translation->isLate()])>{{ $translation->isLate() ? 'Atrasada: era para' : 'Entregar' }} {{ $when($translation->due_at) }}.</span>
                                @elseif ($status === 'cancelled')
                                    <b>Cancelada.</b>
                                @elseif ($status === 'delivered')
                                    Entregada {{ $when($translation->delivered_at) }}.
                                @endif
                            </p>
                        </div>

                        @foreach ($translation->files as $file)
                            <div class="tr-file">
                                <div class="tr-page">
                                    <b>Inglés</b>
                                    <span>{{ $file->name }} <span class="muted">({{ $file->pagesText() }})</span></span>
                                    @if ($mine && $kept)
                                        <a href="{{ route('operator.print-jobs.translations.original', [$translation, $file->id]) }}">Descargar original</a>
                                    @endif
                                </div>
                                <div class="tr-page">
                                    <b>Español</b>
                                    @if ($file->result_path && $kept)
                                        <a href="{{ route('operator.print-jobs.translations.result', [$translation, $file->id]) }}">Descargar traducción</a>
                                    @elseif (! $kept)
                                        <span class="muted">Los archivos ya se borraron.</span>
                                    @elseif (! $canUpload)
                                        <span class="muted">{{ $status === 'awaiting_payment' ? 'Se traduce cuando la paguen.' : 'Sin traducción.' }}</span>
                                    @endif
                                    @if ($canUpload && $status === 'in_progress')
                                        <input type="file" form="{{ $formId }}" name="results[{{ $file->id }}]" accept=".pdf,.doc,.docx" aria-label="Traducción de {{ $file->name }}" required>
                                    @elseif ($canUpload)
                                        <details>
                                            <summary class="hint" style="cursor: pointer;">Cambiar por otra versión</summary>
                                            <input type="file" form="{{ $formId }}" name="results[{{ $file->id }}]" accept=".pdf,.doc,.docx" aria-label="Nueva traducción de {{ $file->name }}">
                                            <button type="submit" form="{{ $formId }}" class="btn btn-outline">Subir y enviar otra vez</button>
                                        </details>
                                    @endif
                                </div>
                            </div>
                        @endforeach

                        @if ($canUpload)
                            <form id="{{ $formId }}" method="POST" enctype="multipart/form-data" action="{{ route('operator.print-jobs.translations.finish', $translation) }}" data-once>@csrf</form>
                        @endif
                        @error('results', $bag) <div class="error" style="padding: 0 18px 12px;">{{ $message }}</div> @enderror
                        @error('results.*', $bag) <div class="error" style="padding: 0 18px 12px;">{{ $message }}</div> @enderror

                        @if ($mine && $kept && $translation->receipt_path)
                            <div class="tr-foot">
                                <span><b>Comprobante de transferencia</b> <span class="muted">recibido {{ $when($translation->receipt_at) }}</span></span>
                                <a href="{{ route('operator.print-jobs.translations.receipt', $translation) }}" target="_blank" rel="noopener">Ver comprobante</a>
                                @if ($status === 'awaiting_payment') <span class="hint" style="width: 100%;">Busca en tu banco un depósito de {{ $money($translation->total) }} con el concepto {{ $translation->transferConcept() }} antes de marcarla pagada.</span> @endif
                            </div>
                        @endif

                        @if ($status === 'awaiting_payment')
                            <div class="tr-foot">
                                @if ($mine)
                                    <form method="POST" action="{{ route('operator.print-jobs.translations.paid', $translation) }}" data-once>
                                        @csrf
                                        <button type="submit" @class(['btn', $translation->receipt_at ? 'btn-outline' : 'btn-dark'])>{{ $translation->receipt_at || $translation->provider->acceptsTransfers() ? 'Pagó en mostrador' : 'Ya pagó '.$money($translation->total) }}</button>
                                    </form>
                                    @if ($translation->receipt_at || $translation->provider->acceptsTransfers())
                                        <form method="POST" action="{{ route('operator.print-jobs.translations.paid', $translation) }}" data-once onsubmit="return confirm('¿Ya viste el depósito de {{ $money($translation->total) }} en tu banco? Una foto se puede falsificar.')">
                                            @csrf
                                            <input type="hidden" name="via" value="transfer">
                                            <button type="submit" @class(['btn', $translation->receipt_at ? 'btn-dark' : 'btn-outline'])>Pagó por transferencia</button>
                                        </form>
                                    @endif
                                    <form method="POST" action="{{ route('operator.print-jobs.translations.cancel', $translation) }}" onsubmit="return confirm('¿Cancelar la traducción {{ $translation->folio }}?')">
                                        @csrf
                                        <button type="submit" class="link-btn">Cancelar</button>
                                    </form>
                                @endif
                                @if ($translation->hasLivePaymentLink())
                                    <div class="tr-link">
                                        <input class="input" type="text" readonly value="{{ $translation->payment_link }}" aria-label="Liga de pago">
                                        <button type="button" class="btn btn-outline" data-copy>Copiar liga</button>
                                    </div>
                                @elseif (! $mine)
                                    <span class="muted">Se paga en {{ $translation->provider->name }} con su folio.</span>
                                @endif
                            </div>
                        @elseif ($canUpload && $status === 'in_progress')
                            <div class="tr-foot">
                                <button type="submit" form="{{ $formId }}" class="btn btn-dark">Subir y enviar al cliente</button>
                                <span class="hint">En PDF o Word. Le llega por WhatsApp.</span>
                            </div>
                        @elseif ($status === 'ready')
                            <div class="tr-foot">
                                @if ($translation->noticeLink())
                                    <a class="btn btn-dark" href="{{ $translation->noticeLink() }}" target="_blank" rel="noopener">Avisarle por WhatsApp</a>
                                @endif
                                <form method="POST" action="{{ route('operator.print-jobs.translations.delivered', $translation) }}" data-once>
                                    @csrf
                                    <button type="submit" @class(['btn', $translation->noticeLink() ? 'btn-outline' : 'btn-dark'])>Ya la entregué</button>
                                </form>
                                <span class="hint">El bot no pudo mandársela. Avísale desde tu WhatsApp: cuando toque la liga del mensaje, le llega sola.</span>
                            </div>
                        @endif
                    </article>
                @endforeach
            </section>
        @endforeach

        @if ($business->translates())
            <section class="card stack" style="padding: 20px; gap: 16px;" aria-labelledby="tr-new-title">
                <div class="stack" style="gap: 4px;">
                    <h2 id="tr-new-title" style="font-size: 18px;">Registrar una traducción</h2>
                    <p class="hint">Para quien trae su archivo al mostrador. Cuenta las páginas y te da el total.</p>
                </div>
                <form class="tr-new" method="POST" enctype="multipart/form-data" action="{{ route('operator.print-jobs.translations.store') }}" data-once>
                    @csrf
                    <div class="field">
                        <label for="tr-phone">Celular del cliente</label>
                        <input id="tr-phone" class="input" name="phone" inputmode="tel" placeholder="744 123 4567" value="{{ old('phone') }}" required>
                        @error('phone', 'order') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field">
                        <label for="tr-name">Nombre (opcional)</label>
                        <input id="tr-name" class="input" name="name" maxlength="60" value="{{ old('name') }}">
                        @error('name', 'order') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field wide">
                        <label for="tr-files">Documentos en inglés</label>
                        <input id="tr-files" type="file" name="files[]" multiple accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.heic,.webp" required>
                        <span class="hint">PDF, Word o fotos, hasta {{ $maxFiles }}.</span>
                        @error('files', 'order') <div class="error">{{ $message }}</div> @enderror
                        @error('files.*', 'order') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="field wide">
                        <label class="check"><input type="checkbox" name="informed" value="1" required> El cliente sabe que no es traducción oficial, que se usa inteligencia artificial, y tiene permiso para traducirlo.</label>
                        @error('informed', 'order') <div class="error">{{ $message }}</div> @enderror
                    </div>
                    <div class="wide"><button type="submit" class="btn btn-dark">Registrar</button></div>
                </form>
            </section>
        @endif
    </main>
    @include('partials.form-scripts')
    <script>
        document.querySelectorAll('[data-copy]').forEach((button) => {
            button.addEventListener('click', async () => {
                const input = button.previousElementSibling;
                input.select();
                try {
                    await navigator.clipboard.writeText(input.value);
                    button.textContent = 'Copiada';
                } catch { /* The text stays selected to copy by hand. */ }
            });
        });
    </script>
@endsection
