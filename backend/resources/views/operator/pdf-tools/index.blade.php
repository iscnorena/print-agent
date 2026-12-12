@extends('layouts.app')

@section('title', 'Herramientas PDF')

@section('header')
    @include('partials.staff-header', ['active' => 'pdf'])
@endsection

@include('operator.pdf-tools._styles')

@section('content')
    @php
        $icons = [
            'merge' => '<path d="M4 4h6v8H4zM14 4h6v8h-6z"/><path d="M7 12v3a3 3 0 0 0 3 3h4a3 3 0 0 0 3-3v-3"/><path d="M12 18v3"/>',
            'split' => '<path d="M9 3h6v8H9z"/><path d="M12 11v3"/><path d="M12 14 6 18M12 14l6 4"/><path d="M3 18h6v3H3zM15 18h6v3h-6z"/>',
            'rotate' => '<path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/>',
        ];
        $maxMb = intdiv(config('printing.max_upload_kb'), 1024);
    @endphp
    <main class="container stack" style="gap: 22px;">
        <div class="tools-head">
            <div class="stack" style="gap: 4px;">
                <h1 style="font-size: 26px;">Herramientas PDF</h1>
                <p class="muted">Arregla el archivo antes de imprimirlo. El resultado se descarga o se manda a la impresora.</p>
            </div>
            <nav class="tools-switch" aria-label="Herramienta">
                @foreach (\App\Http\Controllers\Operator\PdfToolController::TOOLS as $key => $label)
                    <a href="{{ route('operator.pdf-tools.index', ['tool' => $key]) }}" @if ($tool === $key) aria-current="page" @endif>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $icons[$key] !!}</svg>
                        {{ $label }}
                    </a>
                @endforeach
            </nav>
        </div>

        @if ($errors->any())
            <div class="alert alert-error" role="alert" style="max-width: 640px;">{{ $errors->first() }}</div>
        @endif

        @if ($tool === 'merge')
            <form class="card stack tool" method="POST" action="{{ route('operator.pdf-tools.merge') }}" enctype="multipart/form-data" data-once>
                @csrf
                <div class="stack" style="gap: 4px;">
                    <h2>Unir varios PDF en uno</h2>
                    <p class="hint">Quedan en el orden de la lista. Cámbialo con las flechas.</p>
                </div>
                <label class="dropzone">
                    <input id="merge-files" type="file" name="files[]" accept=".pdf,application/pdf" multiple required>
                    <strong>Elegir los PDF</strong>
                    <span class="hint">De 2 a 20 archivos, máximo {{ config('printing.max_request_mb') }} MB entre todos</span>
                </label>
                <ol class="file-list" id="merge-list" aria-label="Orden de los archivos" hidden></ol>
                <div class="alert alert-error" id="merge-too-big" role="alert" data-max-mb="{{ config('printing.max_request_mb') }}" hidden></div>
                <button type="submit" class="btn btn-dark">Unir PDF</button>
            </form>
        @elseif ($tool === 'split')
            <form class="card stack tool" method="POST" action="{{ route('operator.pdf-tools.split') }}" enctype="multipart/form-data" data-once>
                @csrf
                <div class="stack" style="gap: 4px;">
                    <h2>Sacar o separar páginas</h2>
                    <p class="hint">Para imprimir solo una parte, o para repartir un archivo grande.</p>
                </div>
                <label class="dropzone" data-single>
                    <input type="file" name="file" accept=".pdf,application/pdf" required>
                    <strong data-label>Elegir el PDF</strong>
                    <span class="hint">Máximo {{ $maxMb }} MB</span>
                </label>
                <div class="field">
                    <label for="split-pages">Páginas</label>
                    <input id="split-pages" class="input" type="text" name="pages" value="{{ old('pages') }}" placeholder="1-3, 8" inputmode="numeric" autocomplete="off" required>
                    <span class="hint">Separa con comas. Un guion es «de la página a la página».</span>
                </div>
                <fieldset class="choice" style="border: 0; padding: 0; margin: 0;">
                    <legend class="label" style="margin-bottom: 8px;">¿Cómo lo quieres?</legend>
                    <label>
                        <input type="radio" name="mode" value="extract" @checked(old('mode', 'extract') === 'extract')>
                        <span><b>Un solo PDF con esas páginas</b><span>Lo puedes imprimir enseguida.</span></span>
                    </label>
                    <label>
                        <input type="radio" name="mode" value="separate" @checked(old('mode') === 'separate')>
                        <span><b>Cada grupo en su propio PDF</b><span>«1-3, 8» da dos archivos. Se descargan juntos en un zip.</span></span>
                    </label>
                </fieldset>
                <button type="submit" class="btn btn-dark">Separar</button>
            </form>
        @else
            <form class="card stack tool" method="POST" action="{{ route('operator.pdf-tools.rotate.upload') }}" enctype="multipart/form-data" data-once>
                @csrf
                <div class="stack" style="gap: 4px;">
                    <h2>Girar páginas</h2>
                    <p class="hint">Para escaneos o fotos que quedaron de lado o de cabeza. Verás cada página y tocas las que hay que girar.</p>
                </div>
                <label class="dropzone" data-single>
                    <input type="file" name="file" accept=".pdf,application/pdf" required>
                    <strong data-label>Elegir el PDF</strong>
                    <span class="hint">Hasta {{ \App\Http\Controllers\Operator\PdfToolController::MAX_ROTATE_PAGES }} páginas, máximo {{ $maxMb }} MB</span>
                </label>
                <button type="submit" class="btn btn-dark">Ver páginas</button>
            </form>
        @endif
    </main>
@endsection

@push('scripts')
    @include('partials.form-scripts')
    <script>
        (() => {
            // One file: show its name in the box.
            document.querySelectorAll('[data-single]').forEach((box) => {
                const input = box.querySelector('input');
                input.addEventListener('change', () => {
                    const file = input.files[0];
                    box.classList.toggle('has-file', !!file);
                    box.querySelector('[data-label]').textContent = file ? file.name : 'Elegir el PDF';
                });
            });

            // Merge: the chosen files as a list in order, moved with arrows.
            const input = document.getElementById('merge-files');
            const list = document.getElementById('merge-list');
            if (!input) return;
            const tooBig = document.getElementById('merge-too-big');
            const submit = input.form.querySelector('button[type=submit]');
            const megabytes = (bytes) => (bytes / 1048576).toLocaleString('es-MX', { maximumFractionDigits: 1 });
            let files = [];
            // The server refuses a bigger request with a bare error page: warn before sending.
            const checkSize = () => {
                const total = files.reduce((sum, file) => sum + file.size, 0);
                const over = total > Number(tooBig.dataset.maxMb) * 1048576;
                tooBig.hidden = !over;
                tooBig.textContent = over ? `Juntos pesan ${megabytes(total)} MB y el máximo es ${tooBig.dataset.maxMb} MB. Quita alguno y únelos en dos partes.` : '';
                submit.disabled = over;
            };
            const arrow = (d) => `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${d}"/></svg>`;
            const sync = () => {
                const transfer = new DataTransfer();
                files.forEach((file) => transfer.items.add(file));
                input.files = transfer.files;
                list.hidden = files.length === 0;
                checkSize();
                list.innerHTML = '';
                files.forEach((file, i) => {
                    const item = document.createElement('li');
                    item.innerHTML = `<span class="file-name"></span><span class="moves">
                        <button type="button" class="icon-btn" data-move="-1" aria-label="Subir">${arrow('M12 19V5M6 11l6-6 6 6')}</button>
                        <button type="button" class="icon-btn" data-move="1" aria-label="Bajar">${arrow('M12 5v14M6 13l6 6 6-6')}</button>
                        <button type="button" class="icon-btn" data-remove aria-label="Quitar">${arrow('M6 6l12 12M18 6 6 18')}</button></span>`;
                    item.querySelector('.file-name').textContent = file.name;
                    item.querySelector('[data-move="-1"]').disabled = i === 0;
                    item.querySelector('[data-move="1"]').disabled = i === files.length - 1;
                    item.querySelectorAll('[data-move]').forEach((button) => button.addEventListener('click', () => {
                        const j = i + Number(button.dataset.move);
                        [files[i], files[j]] = [files[j], files[i]];
                        sync();
                        list.children[j]?.querySelector(`[data-move="${button.dataset.move}"]:not(:disabled)`)?.focus();
                    }));
                    item.querySelector('[data-remove]').addEventListener('click', () => { files.splice(i, 1); sync(); });
                    list.appendChild(item);
                });
            };
            // Choosing again adds to the list instead of replacing it.
            input.addEventListener('change', () => {
                files = [...files, ...[...input.files].filter((file) => !files.some((kept) => kept.name === file.name && kept.size === file.size))];
                sync();
            });
        })();
    </script>
@endpush
