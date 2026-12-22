@extends('layouts.app')

@section('title', 'Entrar')
@section('public', true)

@section('content')
    <main style="display: flex; align-items: center; justify-content: center; padding: 48px 16px;">
        <div class="stack" style="width: 100%; max-width: 420px; gap: 24px;">
            <div class="stack" style="align-items: center; gap: 14px; text-align: center;">
                <span class="brand-mark" style="width: 56px; height: 56px; border-radius: 14px;">@include('partials.printer-icon')</span>
                <div class="stack" style="gap: 4px;">
                    <h1 style="font-size: 26px;">{{ $business?->name ?? config('app.name') }}</h1>
                    <p class="muted" style="font-size: 15px;">
                        {{ $business ? 'Entra para ver e imprimir los trabajos' : 'Administración de la plataforma' }}
                    </p>
                </div>
            </div>

            <form method="POST" action="{{ url('login') }}" class="card stack" style="padding: 28px; gap: 18px; border-radius: 18px; box-shadow: 0 8px 24px rgba(20, 24, 33, .06);" data-once>
                @csrf
                <div class="field">
                    <label for="email">Correo</label>
                    <input id="email" class="input" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
                    @error('email') <div class="error">{{ $message }}</div> @enderror
                </div>
                <div class="field">
                    <label for="password">{{ $business ? 'Contraseña o PIN' : 'Contraseña' }}</label>
                    <input id="password" class="input" type="password" name="password" required autocomplete="current-password">
                </div>
                <label class="check"><input type="checkbox" name="remember" value="1"> Mantener la sesión abierta</label>
                <button type="submit" class="btn" style="min-height: 52px; font-size: 16px;">Entrar</button>
            </form>

            <p class="hint" style="text-align: center;">{{ $business ? '¿Olvidaste tu contraseña o tu PIN? Pide en la papelería que te lo cambien.' : '¿Olvidaste tu contraseña? Pide al administrador que la cambie.' }}</p>
        </div>
    </main>
@endsection

@push('scripts')
    @include('partials.form-scripts')
@endpush
