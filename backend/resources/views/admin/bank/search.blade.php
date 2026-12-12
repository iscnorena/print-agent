@extends('layouts.app')

@section('title', 'Tema de imágenes')

@section('header')
    @include('partials.staff-header', ['active' => 'bank'])
@endsection

@include('admin.bank.styles')

@section('content')
    <main class="container stack" style="gap: 18px;">
        @include('admin.bank.messages')

        <a href="{{ route('admin.bank.index', ['kind' => 'searches']) }}" style="font-weight: 700; text-decoration: none; width: fit-content;">Volver al banco</a>

        <div class="stack" style="gap: 4px;">
            <h1>{{ $topic->label ?? $topic->words }}</h1>
            <p class="muted">Estas son las imágenes que ve primero quien pide este tema. Elige hasta {{ \App\Services\Images\ImageBank::RESULTS }}.</p>
        </div>

        <form method="POST" action="{{ route('admin.bank.searches.update', $topic) }}" class="card stack" id="chosen-form">
            @csrf
            @method('PUT')
            <div class="picks" id="chosen">
                @foreach ($chosen as $image)
                    <button type="button" class="pick {{ $image->hidden_at ? 'is-hidden' : '' }}" data-id="{{ $image->id }}">
                        <img class="whole" src="{{ $image->adminUrl('thumb') }}" alt="{{ $image->tags }}">
                    </button>
                @endforeach
            </div>
            <div class="row">
                <button type="submit" class="btn" id="save">Guardar</button>
                <p class="hint" id="chosen-note" aria-live="polite"></p>
            </div>
        </form>

        <section class="card stack">
            <form class="field" id="more" action="{{ route('admin.bank.searches.edit', $topic) }}">
                <label for="q">Buscar más en el banco</label>
                <input class="input" type="search" id="q" name="q" value="{{ $search }}" maxlength="100" autocomplete="off">
            </form>
            <div class="picks" id="candidates">@include('admin.bank.candidates')</div>
        </section>

        <form method="POST" action="{{ route('admin.bank.searches.destroy', $topic) }}" onsubmit="return confirm('¿Quitar este tema? Las imágenes se quedan en el banco y la próxima vez se busca desde cero.')">
            @csrf
            @method('DELETE')
            <button type="submit" class="link-btn" style="padding: 8px 0;">Quitar este tema</button>
        </form>
    </main>
@endsection

@push('styles')
    <style>
        .picks { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 10px; min-height: 90px; align-items: start; }
        .pick { position: relative; padding: 0; border: 1px solid var(--line); border-radius: 12px; background: #FFFFFF; overflow: hidden; cursor: pointer; }
        .pick:hover { border-color: var(--accent); }
        .pick::after { position: absolute; right: 6px; bottom: 6px; padding: 2px 9px; border-radius: 999px; font-size: 12px; font-weight: 700; background: var(--ink); color: #FFFFFF; content: 'Agregar'; }
        #chosen .pick::after { content: 'Quitar'; background: var(--surface); color: var(--ink); box-shadow: 0 0 0 1px var(--field); }
        #chosen .pick.is-hidden img { opacity: .3; }
        @media (max-width: 800px) { .picks { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    </style>
@endpush

@push('scripts')
    <script>
        (() => {
            const MAX = {{ \App\Services\Images\ImageBank::RESULTS }};
            const chosen = document.getElementById('chosen');
            const candidates = document.getElementById('candidates');
            const form = document.getElementById('chosen-form');
            const note = document.getElementById('chosen-note');
            const more = document.getElementById('more');
            let timer, request;

            const ids = () => [...chosen.children].map((pick) => pick.dataset.id);
            const count = (message = '') => {
                note.textContent = message || `${ids().length} de ${MAX}`;
                document.getElementById('save').disabled = ids().length === 0;
            };
            const drop = () => candidates.querySelectorAll('.pick').forEach((pick) => { if (ids().includes(pick.dataset.id)) pick.remove(); });

            chosen.addEventListener('click', (event) => {
                const pick = event.target.closest('.pick');
                if (!pick) return;
                pick.classList.contains('is-hidden') ? pick.remove() : candidates.prepend(pick);
                count();
            });
            candidates.addEventListener('click', (event) => {
                const pick = event.target.closest('.pick');
                if (!pick) return;
                if (ids().length >= MAX) { count(`Ya son ${MAX}. Quita una para agregar otra.`); return; }
                chosen.append(pick);
                count();
            });
            form.addEventListener('submit', () => ids().forEach((id) => {
                form.append(Object.assign(document.createElement('input'), { type: 'hidden', name: 'ids[]', value: id }));
            }));

            const load = async () => {
                request?.abort();
                request = new AbortController();
                try {
                    const response = await fetch(`${more.action}?q=${encodeURIComponent(more.q.value)}`, { headers: { 'X-Results': '1' }, signal: request.signal });
                    if (response.ok) { candidates.innerHTML = await response.text(); drop(); }
                } catch (error) {
                    if (error.name !== 'AbortError') count('Sin conexión. Intenta otra vez.');
                }
            };
            more.q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 220); });
            more.addEventListener('submit', (event) => { event.preventDefault(); load(); });
            count();
        })();
    </script>
@endpush
