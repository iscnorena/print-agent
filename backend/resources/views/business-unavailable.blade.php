@extends('layouts.app')

@section('title', 'No disponible')
@section('public', true)

@section('content')
    <main style="display: flex; align-items: center; justify-content: center; padding: 48px 16px;">
        <div class="stack" style="width: 100%; max-width: 420px; gap: 14px; align-items: center; text-align: center;">
            <span class="brand-mark" style="width: 56px; height: 56px; border-radius: 14px;">@include('partials.printer-icon')</span>
            <h1 style="font-size: 24px;">Esta página no está disponible</h1>
            <p class="muted" style="font-size: 15px;">
                Revisa que la dirección esté bien escrita o pregunta en tu papelería por su liga para enviar archivos.
            </p>
        </div>
    </main>
@endsection
