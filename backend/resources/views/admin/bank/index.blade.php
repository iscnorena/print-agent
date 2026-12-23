@extends('layouts.app')

@section('title', 'Banco')

@section('header')
    @include('partials.staff-header', ['active' => 'bank'])
@endsection

@include('admin.bank.styles')

@section('content')
    <main class="container stack" style="gap: 18px;">
        @include('admin.bank.messages')

        <div class="stack" style="gap: 4px;">
            <h1>Banco</h1>
            <p class="muted">Lo que el bot ya tiene guardado para contestar. Lo que cambies aquí vale para todas las papelerías.</p>
        </div>

        <form method="GET" action="{{ route('admin.bank.index') }}" id="search" class="stack" style="gap: 14px;" role="search">
            <input type="hidden" name="kind" value="{{ $kind }}">
            <div class="bank-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="M15.5 15.5 21 21"/></svg>
                <label for="q" class="sr-only">Buscar en el banco</label>
                <input class="input" type="search" id="q" name="q" value="{{ $search }}" maxlength="100" placeholder="Buscar: volcán, Juárez" autocomplete="off">
            </div>
            @if ($kind !== 'searches')
                @php
                    $selects = [
                        'status' => ['Estado', ['' => 'Todas las visibles', 'unreviewed' => 'Sin revisar', 'edited' => 'Editadas', ...($kind === 'images' ? ['sheets' => 'Láminas escolares', 'suggested' => 'Sugeridas para lámina'] : []), ...($kind === 'topics' ? ['no_picture' => 'Sin retrato'] : []), 'hidden' => 'Ocultas']],
                        ...($kind === 'images' ? [
                            'type' => ['Tipo', ['' => 'Fotos e ilustraciones', 'photo' => 'Solo fotos', 'illustration' => 'Solo ilustraciones']],
                            'source' => ['Origen', ['' => 'Cualquier origen', 'pixabay' => 'Pixabay', 'wikimedia' => 'Wikimedia', 'own' => 'Subidas por mí']],
                        ] : []),
                        'sort' => ['Orden', ['' => 'Mejor resultado', 'recent' => 'Más recientes', 'used' => 'Más usadas', 'name' => 'Alfabético']],
                    ];
                @endphp
                <div class="filters">
                    @foreach ($selects as $name => [$label, $options])
                        <select class="input {{ ($filters[$name] ?? '') !== '' ? 'on' : '' }}" name="{{ $name }}" aria-label="{{ $label }}">
                            @foreach ($options as $value => $text)
                                <option value="{{ $value }}" @selected(($filters[$name] ?? '') === $value)>{{ $text }}</option>
                            @endforeach
                        </select>
                    @endforeach
                    <noscript><button type="submit" class="btn btn-outline">Buscar</button></noscript>
                </div>
            @endif
        </form>

        <div id="results">@include('admin.bank.results')</div>

        @if ($kind === 'images')
            <details class="add" @if ($errors->hasAny(['files', 'tags', 'kind'])) open @endif>
                <summary>Subir imágenes mías</summary>
                <div>
                    <form method="POST" action="{{ route('admin.bank.images.store') }}" enctype="multipart/form-data" class="stack">
                        @csrf
                        <div class="field">
                            <label for="files">Imágenes (hasta 10)</label>
                            <input class="input" style="padding: 10px 14px;" type="file" id="files" name="files[]" accept="image/*,.heic" multiple required>
                        </div>
                        <div class="field">
                            <label for="tags">Palabras con las que se encuentran</label>
                            <input class="input" id="tags" name="tags" value="{{ old('tags') }}" maxlength="1000" placeholder="contaminación, aire, fábrica, humo" required>
                            <p class="hint">Se usan las mismas para todas las que subas juntas.</p>
                        </div>
                        <div class="field">
                            <label for="asked_as">Es una lámina escolar: así la piden (opcional)</label>
                            <textarea class="input" id="asked_as" name="asked_as" rows="3" maxlength="1000" placeholder="plato del buen comer&#10;plato del bien comer">{{ old('asked_as') }}</textarea>
                            <p class="hint">Una forma por línea. Cuando alguien la pide así, sale primero esta imagen.</p>
                        </div>
                        <div class="row">
                            <label class="check"><input type="radio" name="kind" value="illustration" checked> Ilustración</label>
                            <label class="check"><input type="radio" name="kind" value="photo" @checked(old('kind') === 'photo')> Foto</label>
                        </div>
                        <div><button type="submit" class="btn">Subir al banco</button></div>
                    </form>
                </div>
            </details>
        @elseif ($kind === 'topics')
            <details class="add" @if ($errors->has('name')) open @endif>
                <summary>Traer una de Wikipedia</summary>
                <div>
                    <form method="POST" action="{{ route('admin.bank.topics.store') }}" class="row" style="align-items: flex-end;">
                        @csrf
                        <div class="field" style="flex: 1 1 260px;">
                            <label for="name">Personaje o tema</label>
                            <input class="input" id="name" name="name" value="{{ old('name') }}" maxlength="100" placeholder="Belisario Domínguez" required>
                        </div>
                        <button type="submit" class="btn">Traer</button>
                    </form>
                </div>
            </details>
        @else
            <details class="add" @if ($errors->has('topic')) open @endif>
                <summary>Elegir las imágenes de un tema nuevo</summary>
                <div>
                    <form method="POST" action="{{ route('admin.bank.searches.store') }}" class="row" style="align-items: flex-end;">
                        @csrf
                        <div class="field" style="flex: 1 1 260px;">
                            <label for="topic">Lo que escribe el cliente</label>
                            <input class="input" id="topic" name="topic" value="{{ old('topic') }}" maxlength="100" placeholder="contaminación ambiental" required>
                        </div>
                        <button type="submit" class="btn">Elegir imágenes</button>
                    </form>
                </div>
            </details>
        @endif
    </main>
    <div class="undo" id="undo" role="status" hidden>Imagen oculta <button type="button">Deshacer</button></div>
@endsection

@push('scripts')
    <script>
        (() => {
            const form = document.getElementById('search');
            const results = document.getElementById('results');
            const undo = document.getElementById('undo');
            let timer, request, undoTimer, hidden;

            const address = () => {
                const query = new URLSearchParams([...new FormData(form)].filter(([, value]) => value.trim() !== ''));
                return form.action + '?' + query;
            };
            const load = async (url) => {
                request?.abort();
                const mine = request = new AbortController();
                results.classList.add('loading');
                try {
                    const response = await fetch(url, { headers: { 'X-Results': '1' }, signal: mine.signal });
                    if (!response.ok || response.redirected) { location.assign(url); return; }
                    results.innerHTML = await response.text();
                    history.replaceState(null, '', url);
                } catch (error) {
                    if (error.name === 'AbortError') return;
                }
                results.classList.remove('loading');
            };

            form.q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => load(address()), 220); });
            form.addEventListener('submit', (event) => { event.preventDefault(); clearTimeout(timer); load(address()); });
            form.querySelectorAll('select').forEach((select) => select.addEventListener('change', () => {
                select.classList.toggle('on', select.value !== '');
                load(address());
            }));

            // Reviewing image after image without losing the place on the page.
            const send = async (action, data) => {
                try {
                    const response = await fetch(action, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
                    if (!response.ok) { location.reload(); return false; }
                } catch { return false; }
                await load(location.href);
                return true;
            };
            results.addEventListener('submit', async (event) => {
                if (!event.target.closest('.shelf-actions')) return;
                event.preventDefault();
                const data = new FormData(event.target);
                const action = event.target.action;
                undo.hidden = true;
                if (await send(action, data) && data.get('mark') === 'hidden' && data.get('on') === '1') {
                    data.set('on', '0');
                    hidden = [action, data];
                    undo.hidden = false;
                    clearTimeout(undoTimer);
                    undoTimer = setTimeout(() => { undo.hidden = true; }, 8000);
                }
            });
            undo.querySelector('button').addEventListener('click', () => { undo.hidden = true; send(...hidden); });
        })();
    </script>
@endpush
