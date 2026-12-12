@extends('layouts.app')

@section('title', $topic->title)

@section('header')
    @include('partials.staff-header', ['active' => 'bank'])
@endsection

@include('admin.bank.styles')

@section('content')
    <main class="container stack" style="gap: 18px;">
        @include('admin.bank.messages')

        <a href="{{ route('admin.bank.index', ['kind' => 'topics']) }}" style="font-weight: 700; text-decoration: none; width: fit-content;">Volver al banco</a>

        <div class="row" style="justify-content: space-between;">
            <h1>{{ $topic->title }}</h1>
            @include('admin.bank.state', ['item' => $topic, 'action' => route('admin.bank.topics.mark', $topic), 'nextUrl' => $next ? route('admin.bank.topics.edit', $next) : null])
        </div>
        @if ($topic->hidden_at)
            <p class="hint">Está oculta: a quien la pida, el bot le dice que no encontró información.</p>
        @endif

        <div class="split">
            <form method="POST" action="{{ route('admin.bank.topics.update', $topic) }}" enctype="multipart/form-data" id="topic" data-preview="{{ route('admin.bank.topics.preview', $topic) }}" class="card stack split-main">
                @csrf
                @method('PUT')
                <div class="field">
                    <label for="title">Título</label>
                    <input class="input" id="title" name="title" value="{{ old('title', $topic->title) }}" maxlength="150" required>
                </div>
                <div class="field">
                    <label for="text">Texto</label>
                    <textarea class="input" id="text" name="text" rows="22" required>{{ old('text', $text) }}</textarea>
                    <p class="hint">Deja un renglón vacío entre párrafos. Empieza con ## para un subtítulo. Solo se imprime lo que cabe en una hoja.</p>
                </div>
                <div class="field">
                    <label for="picture">Cambiar el retrato</label>
                    <div class="row" style="flex-wrap: nowrap;">
                        @if ($topic->image_path)
                            <img class="line-picture" src="{{ $topic->adminUrl('thumb') }}" alt="Retrato actual">
                        @endif
                        <input class="input" style="padding: 10px 14px; min-width: 0;" type="file" id="picture" name="picture" accept="image/*,.heic">
                    </div>
                    @if ($topic->image_path)
                        <label class="check"><input type="checkbox" name="remove_picture" value="1" @checked(old('remove_picture'))> Sin retrato</label>
                    @endif
                </div>
                <div class="field">
                    <label for="credit">Autor del retrato nuevo (opcional)</label>
                    <input class="input" id="credit" name="credit" value="{{ old('credit') }}" maxlength="150">
                    <p class="hint">Se imprime al pie de la hoja, en letra chica.</p>
                </div>
                <div class="row">
                    <button type="submit" class="btn">Guardar</button>
                    <button type="button" class="btn btn-outline" id="see">Ver cómo queda</button>
                </div>
            </form>

            <div class="split-side stack">
                <div class="stack" style="gap: 8px;">
                    <img class="paper" id="paper" alt="Cómo sale la hoja impresa">
                    <p class="hint" id="paper-note" aria-live="polite">{{ $shop ? "Con la leyenda de {$shop->name}. Cada papelería lleva la suya." : 'Cada papelería le pone su leyenda.' }}</p>
                </div>
                <div class="card stack" style="gap: 10px; font-size: 14px;">
                    <p>{{ $topic->times_used === 1 ? 'La han pedido 1 vez.' : "La han pedido {$topic->times_used} veces." }}</p>
                    @if ($topic->queries->isNotEmpty())
                        <p>Se encuentra como: {{ $topic->queries->pluck('query')->implode(', ') }}</p>
                    @endif
                    <p><a href="{{ $topic->url }}" target="_blank" rel="noopener noreferrer">Ver el artículo en Wikipedia</a></p>
                    <form method="POST" action="{{ route('admin.bank.topics.refetch', $topic) }}" onsubmit="return confirm('Se pierde lo que hayas editado en esta hoja. ¿Traerla otra vez de Wikipedia?')">
                        @csrf
                        <button type="submit" class="btn btn-outline">Volver a traer de Wikipedia</button>
                    </form>
                </div>
            </div>
        </div>
    </main>
@endsection

@push('scripts')
    <script>
        (() => {
            const form = document.getElementById('topic');
            const paper = document.getElementById('paper');
            const note = document.getElementById('paper-note');
            const see = document.getElementById('see');
            const usual = note.textContent;

            const show = async () => {
                see.disabled = true;
                note.textContent = 'Armando la hoja…';
                const data = new FormData(form);
                data.delete('_method');
                try {
                    const response = await fetch(form.dataset.preview, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
                    if (!response.ok) {
                        const problem = response.status === 422 ? await response.json() : {};
                        throw new Error(problem.message || 'No se pudo armar la hoja. Intenta otra vez.');
                    }
                    URL.revokeObjectURL(paper.src);
                    paper.src = URL.createObjectURL(await response.blob());
                    note.textContent = usual;
                } catch (error) {
                    note.textContent = error instanceof TypeError ? 'Sin conexión. Intenta otra vez.' : error.message;
                }
                see.disabled = false;
            };

            see.addEventListener('click', async () => {
                await show();
                paper.scrollIntoView({ block: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            });
            show();
        })();
    </script>
@endpush
