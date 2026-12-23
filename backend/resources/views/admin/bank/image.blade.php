@extends('layouts.app')

@section('title', 'Imagen del banco')

@section('header')
    @include('partials.staff-header', ['active' => 'bank'])
@endsection

@include('admin.bank.styles')

@section('content')
    <main class="container stack" style="gap: 18px;">
        @include('admin.bank.messages')

        <a href="{{ route('admin.bank.index') }}" style="font-weight: 700; text-decoration: none; width: fit-content;">Volver al banco</a>

        <div class="split">
            <div class="split-main stack">
                <div class="card" style="padding: 12px;">
                    <img src="{{ $image->adminUrl('full') }}" alt="{{ $image->tags }}" style="display: block; width: 100%; max-height: 70vh; object-fit: contain;">
                </div>
                @include('admin.bank.state', ['item' => $image, 'action' => route('admin.bank.images.mark', $image), 'nextUrl' => $next ? route('admin.bank.images.edit', $next) : null])
                @if ($image->hidden_at)
                    <p class="hint">Está oculta: no sale en ninguna papelería, aunque Pixabay la vuelva a ofrecer.</p>
                @endif
            </div>
            <div class="split-side stack">
                <form method="POST" action="{{ route('admin.bank.images.update', $image) }}" enctype="multipart/form-data" class="card stack">
                    @csrf
                    @method('PUT')
                    @php
                        // Words customers found it with that are not in its tags: shown, so they can be taken out.
                        $learned = array_diff(\App\Services\Images\ImageBank::words($image->keywords), \App\Services\Images\ImageBank::words($image->tags.' '.$image->asked_as));
                    @endphp
                    <div class="field">
                        <label for="tags">Palabras con las que se encuentra</label>
                        <textarea class="input" id="tags" name="tags" rows="5" maxlength="1000" required>{{ old('tags', implode(', ', [$image->tags, ...$learned])) }}</textarea>
                        <p class="hint">Sepáralas con comas. Los acentos no importan.</p>
                    </div>
                    <div class="field">
                        <label for="asked_as">Es una lámina escolar: así la piden (opcional)</label>
                        <textarea class="input" id="asked_as" name="asked_as" rows="3" maxlength="1000" placeholder="plato del buen comer&#10;plato del bien comer">{{ old('asked_as', $image->asked_as ?? $suggestion) }}</textarea>
                        <p class="hint">{{ $suggestion ? 'Así la piden más. Agrega otras formas, una por línea, y guarda para que salga siempre primero.' : 'Una forma por línea. Cuando alguien la pide así, sale primero esta imagen.' }}</p>
                    </div>
                    <div class="row">
                        <label class="check"><input type="radio" name="kind" value="illustration" @checked(old('kind', $image->kind) === 'illustration')> Ilustración</label>
                        <label class="check"><input type="radio" name="kind" value="photo" @checked(old('kind', $image->kind) === 'photo')> Foto</label>
                    </div>
                    <div class="field">
                        <label for="file">Reemplazar la imagen</label>
                        <input class="input" style="padding: 10px 14px;" type="file" id="file" name="file" accept="image/*,.heic">
                        <p class="hint">La anterior se borra.</p>
                    </div>
                    <button type="submit" class="btn">Guardar</button>
                </form>
                <div class="card stack" style="gap: 8px; font-size: 14px;">
                    <p>{{ $image->uses_count === 0 ? 'Nadie la ha elegido todavía.' : ($image->uses_count === 1 ? 'La han elegido 1 vez.' : "La han elegido {$image->uses_count} veces.") }}</p>
                    <p class="num">{{ $image->width }} × {{ $image->height }} puntos</p>
                    <p>
                        @if ($image->page_url)
                            De {{ $image->author ?: 'autor desconocido' }}, en <a href="{{ $image->page_url }}" target="_blank" rel="noopener noreferrer">{{ $image->source === 'wikimedia' ? 'Wikimedia' : 'Pixabay' }}</a>
                        @else
                            Subida desde el admin
                        @endif
                    </p>
                    @if ($searches->isNotEmpty())
                        <p>Sale en estos temas:</p>
                        <div class="row">
                            @foreach ($searches as $search)
                                <a href="{{ route('admin.bank.searches.edit', $search) }}">{{ $search->label ?? $search->words }}</a>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </main>
@endsection
