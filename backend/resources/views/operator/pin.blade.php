@extends('layouts.app')

@section('title', 'Elige tu PIN')

@push('styles')
    <style>
        .pin-input { text-align: center; font-size: 28px; font-weight: 700; letter-spacing: .5em; text-indent: .5em; min-height: 60px; }
    </style>
@endpush

@section('content')
    <main style="display: flex; align-items: center; justify-content: center; padding: 48px 16px;">
        <div class="stack" style="width: 100%; max-width: 420px; gap: 24px;">
            <div class="stack" style="gap: 6px; text-align: center;">
                <h1 style="font-size: 26px;">Hola, {{ auth()->user()->name }}</h1>
                <p class="muted" style="font-size: 15px;">Elige tu PIN de 4 números. Con él vas a entrar desde ahora; no se lo des a nadie.</p>
            </div>

            <form method="POST" action="{{ route('operator.print-jobs.pin.update') }}" class="card stack" style="padding: 28px; gap: 18px; border-radius: 18px;" data-once>
                @csrf
                @method('PUT')
                <div class="field">
                    <label for="pin">PIN nuevo</label>
                    <input id="pin" class="input pin-input" type="password" name="pin" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" title="4 números" required autofocus autocomplete="new-password" @error('pin') aria-invalid="true" aria-describedby="pin-error" @enderror>
                    @error('pin') <div class="error" id="pin-error" role="alert">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="pin_confirmation">Escríbelo otra vez</label>
                    <input id="pin_confirmation" class="input pin-input" type="password" name="pin_confirmation" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" title="4 números" required autocomplete="new-password">
                </div>
                <button type="submit" class="btn" style="min-height: 52px; font-size: 16px;">Guardar mi PIN</button>
            </form>

            <form method="POST" action="{{ route('logout') }}" style="text-align: center;">
                @csrf
                <button type="submit" class="link-btn">Salir</button>
            </form>
        </div>
    </main>
@endsection

@push('scripts')
    @include('partials.form-scripts')
@endpush
