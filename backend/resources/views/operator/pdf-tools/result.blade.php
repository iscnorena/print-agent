@extends('layouts.app')

@section('title', $name)

@section('header')
    @include('partials.staff-header', ['active' => 'pdf', 'printers' => $printers])
@endsection

@include('operator.pdf-tools._styles')

@section('content')
    <main class="container stack" style="gap: 18px;">
        <a href="{{ route('operator.pdf-tools.index') }}" class="link-btn" style="padding-left: 0; align-self: flex-start;">Herramientas PDF</a>

        <section class="card tool result" aria-labelledby="result-name" style="max-width: 760px;">
            <div class="result-sheet">
                <a href="{{ route('operator.pdf-tools.page', [$token, $shown, 'large' => 1]) }}" target="_blank" rel="noopener">
                    <img src="{{ route('operator.pdf-tools.page', [$token, $shown]) }}" alt="Página {{ $shown }}">
                    <span>Ver en grande</span>
                </a>
            </div>

            <div class="stack" style="gap: 18px;">
                <div class="stack" style="gap: 4px;">
                    <p class="muted" style="font-size: 14px;">Listo</p>
                    <h1 id="result-name" class="result-name">{{ $name }}</h1>
                    <p class="muted">{{ $pages === 1 ? '1 página' : "{$pages} páginas" }}. Se guarda {{ \App\Services\Documents\PdfWorkspace::HOURS }} horas.</p>
                </div>

                <a href="{{ route('operator.pdf-tools.download', $token) }}" class="btn btn-outline" download>
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11m0 0-4.5-4.5M12 15l4.5-4.5M5 20h14"/></svg>
                    Descargar
                </a>

                @if ($printers->isEmpty())
                    <div class="alert alert-warn">No hay impresoras activas en este negocio.</div>
                @else
                    <form class="stack" style="gap: 14px; padding-top: 16px; border-top: 1px solid var(--line-soft);" method="POST" action="{{ route('operator.print-jobs.store') }}" data-once>
                        @csrf
                        <input type="hidden" name="pdf_token" value="{{ $token }}">
                        <h2 style="font-size: 16px;">Imprimir</h2>

                        @if ($printers->count() > 1)
                            <div class="field">
                                <label for="printer_id">Impresora</label>
                                <select id="printer_id" name="printer_id" class="input">
                                    @foreach ($printers as $printer)
                                        <option value="{{ $printer->id }}" @selected(old('printer_id') == $printer->id)>{{ $printer->name }}, {{ $printer->isOnline() ? 'conectada' : 'sin conexión' }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @else
                            <input type="hidden" name="printer_id" value="{{ $printers->first()->id }}">
                        @endif

                        <div class="grid-2">
                            <div class="field">
                                <label for="copies" style="font-size: 13px;">Copias</label>
                                <input id="copies" class="input" type="number" name="copies" min="1" max="100" value="{{ old('copies', 1) }}" required>
                            </div>
                            <div class="field">
                                <label for="page_range" style="font-size: 13px;">Páginas</label>
                                <input id="page_range" class="input" type="text" name="page_range" value="{{ old('page_range') }}" placeholder="Todas" inputmode="numeric">
                            </div>
                            <div class="field">
                                <label for="duplex" style="font-size: 13px;">Caras</label>
                                <select id="duplex" name="duplex" class="input">
                                    <option value="simplex" @selected(old('duplex') === 'simplex')>Una cara</option>
                                    <option value="long" @selected(old('duplex') === 'long')>Doble (borde largo)</option>
                                    <option value="short" @selected(old('duplex') === 'short')>Doble (borde corto)</option>
                                </select>
                            </div>
                            <div class="field">
                                <label for="color" style="font-size: 13px;">Tinta</label>
                                <select id="color" name="color" class="input">
                                    <option value="0">B/N</option>
                                    <option value="1" @selected(old('color'))>Color</option>
                                </select>
                            </div>
                        </div>
                        @foreach (['files', 'printer_id', 'copies', 'page_range', 'duplex', 'color'] as $field)
                            @error($field) <div class="error">{{ $message }}</div> @enderror
                        @endforeach

                        <button type="submit" class="btn btn-dark">@include('partials.printer-icon') Imprimir</button>
                    </form>
                @endif
            </div>
        </section>
    </main>
@endsection

@push('scripts')
    @include('partials.form-scripts')
@endpush
