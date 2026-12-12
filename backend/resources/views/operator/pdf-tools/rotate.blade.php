@extends('layouts.app')

@section('title', 'Girar páginas')

@section('header')
    @include('partials.staff-header', ['active' => 'pdf'])
@endsection

@include('operator.pdf-tools._styles')

@section('content')
    <main class="container stack" style="gap: 18px;">
        <a href="{{ route('operator.pdf-tools.index', ['tool' => 'rotate']) }}" class="link-btn" style="padding-left: 0; align-self: flex-start;">Herramientas PDF</a>
        <div class="stack" style="gap: 4px;">
            <h1 style="font-size: 24px; overflow-wrap: anywhere;">{{ $name }}</h1>
            <p class="muted">Toca una página para girarla a la derecha. Cada toque son 90°. {{ $pages === 1 ? '1 página.' : "{$pages} páginas." }}</p>
        </div>

        @if ($errors->any())
            <div class="alert alert-error" role="alert">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('operator.pdf-tools.rotate', $token) }}" class="stack" style="gap: 8px;" data-once>
            @csrf
            <div class="sheets">
                @for ($page = 1; $page <= $pages; $page++)
                    <button type="button" class="sheet" data-angle="0" aria-label="Página {{ $page }}, sin girar">
                        <span class="sheet-frame"><img src="{{ route('operator.pdf-tools.page', [$token, $page]) }}" alt="" loading="lazy"></span>
                        <span class="sheet-label">{{ $page }} <span class="sheet-turn"></span></span>
                        <input type="hidden" name="angles[{{ $page }}]" value="0">
                    </button>
                @endfor
            </div>

            <div class="rotate-bar">
                @if ($pages > 1)
                    <button type="button" class="btn btn-outline" data-all="90">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/></svg>
                        Girar todas
                    </button>
                @endif
                <button type="button" class="btn btn-outline" data-all="0" hidden>Dejarlas como estaban</button>
                <span class="spacer"></span>
                <button type="submit" class="btn btn-dark" disabled>Guardar giros</button>
            </div>
        </form>
    </main>
@endsection

@push('scripts')
    @include('partials.form-scripts')
    <script>
        (() => {
            const sheets = [...document.querySelectorAll('.sheet')];
            const save = document.querySelector('.rotate-bar [type=submit]');
            const reset = document.querySelector('[data-all="0"]');
            const set = (sheet, angle) => {
                angle = ((angle % 360) + 360) % 360;
                sheet.dataset.angle = angle;
                sheet.querySelector('input').value = angle;
                // Keep turning the same way: 270 → 360 instead of spinning back.
                const turns = Number(sheet.dataset.turns || 0);
                sheet.querySelector('img').style.transform = `rotate(${turns}deg)`;
                sheet.querySelector('.sheet-turn').textContent = `${angle}°`;
                sheet.setAttribute('aria-label', `Página ${sheet.querySelector('.sheet-label').firstChild.textContent.trim()}, ${angle ? `girada ${angle}°` : 'sin girar'}`);
                const any = sheets.some((s) => s.dataset.angle !== '0');
                save.disabled = !any;
                reset.hidden = !any;
            };
            sheets.forEach((sheet) => sheet.addEventListener('click', () => {
                sheet.dataset.turns = Number(sheet.dataset.turns || 0) + 90;
                set(sheet, Number(sheet.dataset.angle) + 90);
            }));
            document.querySelectorAll('[data-all]').forEach((button) => button.addEventListener('click', () => {
                const step = Number(button.dataset.all);
                sheets.forEach((sheet) => {
                    if (step === 0) {
                        sheet.dataset.turns = 0;
                        set(sheet, 0);
                    } else {
                        sheet.dataset.turns = Number(sheet.dataset.turns || 0) + step;
                        set(sheet, Number(sheet.dataset.angle) + step);
                    }
                });
            }));
        })();
    </script>
@endpush
