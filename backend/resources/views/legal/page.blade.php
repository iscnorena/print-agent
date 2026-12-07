{{-- Shared frame for the public legal pages: plain reading column, works on any host. --}}
@extends('layouts.app')

@section('public', true)

@section('header')
    <header class="topbar topbar-narrow">
        <div class="topbar-inner">
            <span class="brand">
                <span class="brand-mark">@include('partials.printer-icon')</span>
                <span class="brand-name"><strong>{{ $business?->name ?? config('privacy.owner') }}</strong><span>Impresiones</span></span>
            </span>
        </div>
    </header>
@endsection

@push('styles')
    <style>
        .topbar-narrow .topbar-inner { max-width: 680px; }
        .legal { max-width: 680px; margin: 0 auto; padding: 32px 20px 56px; display: flex; flex-direction: column; gap: 28px; }
        .legal-head { display: flex; flex-direction: column; gap: 8px; }
        .legal-head h1 { font-size: clamp(26px, 6vw, 32px); }
        .legal-head p { color: var(--ink-2); font-size: 16px; }
        .legal-date { color: var(--muted); font-size: 13px; font-weight: 500; }

        /* The one thing to read if you read nothing else. */
        .brief { margin: 0; padding: 18px 20px; background: var(--surface); border: 1px solid var(--line); border-left: 4px solid var(--accent); border-radius: 4px 14px 14px 4px; display: grid; gap: 14px; }
        .brief div { display: grid; grid-template-columns: 150px 1fr; gap: 4px 16px; }
        .brief dt { font-size: 14px; font-weight: 700; color: var(--ink); }
        .brief dd { margin: 0; font-size: 15px; color: var(--ink-2); }
        @media (max-width: 520px) { .brief div { grid-template-columns: 1fr; } }

        .legal section { display: flex; flex-direction: column; gap: 10px; }
        .legal h2 { font-size: 18px; font-weight: 700; }
        .legal section p, .legal li { font-size: 16px; line-height: 1.65; color: var(--ink-2); }
        .legal ul, .legal ol { margin: 0; padding-left: 22px; display: flex; flex-direction: column; gap: 6px; }
        .legal strong { color: var(--ink); }
        .legal a { font-weight: 600; text-underline-offset: 3px; }
        .legal-foot { padding-top: 20px; border-top: 1px solid var(--line); color: var(--muted); font-size: 14px; }
    </style>
@endpush

@section('content')
    <main class="legal">
        @yield('legal')
    </main>
@endsection
