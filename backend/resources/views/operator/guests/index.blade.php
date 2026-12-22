@extends('layouts.app')

@section('title', 'Invitados')

@section('header')
    @include('partials.staff-header', ['active' => 'guests'])
@endsection

@push('styles')
    <style>
        .guest-form { display: grid; grid-template-columns: minmax(0, 1.2fr) 150px minmax(0, 1fr) auto; align-items: start; gap: 12px; }
        .guest-form .field { gap: 6px; }
        .guest-form .btn { margin-top: 27px; }

        /* The pass just made: said out loud across the counter, so the code is the biggest thing on the page. */
        .pass { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 16px 24px; padding: 22px 24px; border-radius: 16px; background: var(--accent-soft); color: var(--accent-ink); }
        .pass-code { font-size: clamp(30px, 7vw, 46px); font-weight: 800; line-height: 1.1; letter-spacing: .04em; white-space: nowrap; }
        .pass p { margin: 0; }
        .pass-actions { display: flex; flex-wrap: wrap; gap: 10px; }

        .guests-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
        .guest-search { display: flex; gap: 8px; flex: 0 1 340px; }
        .guest-search .input { min-width: 0; }
        .guest-list { list-style: none; margin: 0; padding: 0; }
        .guest-list li { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto; align-items: center; gap: 4px 16px; padding: 12px 0; border-top: 1px solid var(--line-soft); }
        .guest-list b { overflow-wrap: anywhere; }
        .guest-phone { display: block; color: var(--muted); font-size: 14px; font-variant-numeric: tabular-nums; }
        .guest-state { font-size: 14px; font-weight: 600; color: var(--ink-2); }
        .guest-state.is-in { color: var(--ok); }
        .guest-state.is-late { color: var(--warn); }
        .guest-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; align-items: center; }
        .guest-actions a { text-decoration: none; }
        @media (max-width: 760px) {
            .guest-form { grid-template-columns: 1fr; }
            .guest-form .btn { margin-top: 0; }
            .pass { grid-template-columns: 1fr; }
            .guest-list li { grid-template-columns: minmax(0, 1fr); }
            .guest-actions { justify-content: flex-start; margin-left: -8px; }
        }
    </style>
@endpush

@section('content')
    @php $day = fn ($at): string => $at->copy()->timezone(config('printing.display_timezone'))->translatedFormat('j \d\e F'); @endphp
    <main class="container stack" style="gap: 24px;">
        @if (session('status'))
            <div class="alert alert-ok" role="status">{{ session('status') }}</div>
        @endif

        <div class="stack" style="gap: 4px;">
            <h1 style="font-size: 26px;">Invitados</h1>
            <p class="muted">Registra a quien puede usar el bot de WhatsApp y dale su código. Solo funciona desde su propio celular.</p>
        </div>

        @if (! $business->sender()->guests_only && ! auth()->user()->isCashier())
            <div class="alert alert-warn">Ahora el bot está abierto a todos, con código o sin él. Para que solo entren tus invitados, se cambia en Configuración: «¿Quién puede usar el bot?».</div>
        @endif

        @if ($new)
            <section class="pass" aria-label="Código nuevo" role="status">
                <div class="stack" style="gap: 6px;">
                    <p>El código de <b>{{ $new->name }}</b> es</p>
                    <p class="pass-code">{{ $new->code }}</p>
                    <p>
                        @if ($business->botNumber())
                            Que le escriba al {{ implode(' ', [substr($business->botNumber(), 0, 3), substr($business->botNumber(), 3, 3), substr($business->botNumber(), 6)]) }} desde el {{ $new->formattedPhone() }}.
                        @else
                            Que le escriba al bot desde el {{ $new->formattedPhone() }}.
                        @endif
                        Vence el {{ $day($new->code_expires_at) }}.
                    </p>
                </div>
                <div class="pass-actions">
                    <a class="btn btn-dark" href="{{ route('operator.print-jobs.guests.card', $new) }}" target="_blank">Imprimir tarjeta</a>
                </div>
            </section>
        @endif

        <section class="card" aria-label="Registrar invitado" style="padding: 20px 22px;">
            <form class="guest-form" method="POST" action="{{ route('operator.print-jobs.guests.store') }}" data-once>
                @csrf
                <div class="field">
                    <label for="guest-name" class="label">Nombre</label>
                    <input id="guest-name" class="input" name="name" maxlength="60" value="{{ old('name') }}" required autocomplete="off">
                    @error('name') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="guest-country" class="label">País</label>
                    <select id="guest-country" class="input" name="country">
                        @foreach (\App\Models\Guest::COUNTRIES as $code => $label)
                            <option value="{{ $code }}" @selected(old('country', '52') === (string) $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('country') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="guest-phone" class="label">Celular a 10 dígitos</label>
                    <input id="guest-phone" class="input" type="tel" name="phone" inputmode="tel" maxlength="20" value="{{ old('phone') }}" required autocomplete="off">
                    @error('phone') <div class="error">{{ $message }}</div> @enderror
                </div>
                <button type="submit" class="btn btn-dark">Generar código</button>
            </form>
        </section>

        <section class="card stack" style="gap: 12px; padding: 20px 22px;" aria-labelledby="guests-title">
            <div class="guests-head">
                <div>
                    <h2 id="guests-title" style="font-size: 18px;">{{ $total }} {{ $total === 1 ? 'invitado' : 'invitados' }}</h2>
                    <p class="hint">{{ $inside }} ya {{ $inside === 1 ? 'entró' : 'entraron' }} con su código.</p>
                </div>
                @if ($total > 0)
                    <form class="guest-search" method="GET" action="{{ route('operator.print-jobs.guests') }}" role="search">
                        <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Nombre o celular" aria-label="Buscar invitado">
                        <button type="submit" class="btn btn-outline">Buscar</button>
                    </form>
                @endif
            </div>

            @if ($guests->isEmpty())
                <p class="muted">{{ $search !== '' ? 'Nadie en la lista coincide con «'.$search.'».' : 'Todavía no hay nadie. Registra arriba al primero.' }}</p>
            @else
                <ul class="guest-list">
                    @foreach ($guests as $guest)
                        <li>
                            <div><b>{{ $guest->name }}</b> <span class="guest-phone">{{ $guest->formattedPhone() }}</span></div>
                            @if ($guest->activated_at)
                                <span class="guest-state is-in">Entró el {{ $day($guest->activated_at) }}</span>
                            @elseif ($guest->codeExpired())
                                <span class="guest-state is-late">Su código venció el {{ $day($guest->code_expires_at) }}</span>
                            @else
                                <span class="guest-state">Falta que escriba {{ $guest->code }}</span>
                            @endif
                            <div class="guest-actions">
                                @if (! $guest->activated_at)
                                    @if (! $guest->codeExpired())
                                        <a class="link-btn" href="{{ route('operator.print-jobs.guests.card', $guest) }}" target="_blank" aria-label="Tarjeta de {{ $guest->name }}">Tarjeta</a>
                                    @endif
                                    <form method="POST" action="{{ route('operator.print-jobs.guests.renew', $guest) }}">
                                        @csrf
                                        <button type="submit" class="link-btn" aria-label="Dar otro código a {{ $guest->name }}">Otro código</button>
                                    </form>
                                @endif
                                @unless (auth()->user()->isCashier())
                                <form method="POST" action="{{ route('operator.print-jobs.guests.destroy', $guest) }}" data-name="{{ $guest->name }}" onsubmit="return confirm('¿Quitar a ' + this.dataset.name + '? Para volver a entrar necesitará registrarse otra vez.')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="link-btn" aria-label="Quitar a {{ $guest->name }}">Quitar</button>
                                </form>
                                @endunless
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($guests->hasPages())
                    <nav class="row" aria-label="Páginas" style="justify-content: space-between;">
                        @if ($guests->previousPageUrl()) <a class="btn btn-outline" href="{{ $guests->previousPageUrl() }}">Más nuevos</a> @else <span></span> @endif
                        @if ($guests->nextPageUrl()) <a class="btn btn-outline" href="{{ $guests->nextPageUrl() }}">Más antiguos</a> @endif
                    </nav>
                @endif
            @endif
        </section>
    </main>
@endsection

@push('scripts')
    @include('partials.form-scripts')
@endpush
