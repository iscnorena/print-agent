@php
    $accent = $business?->primary_color ?? '#C8157A';
    $brandName = $business?->name ?? config('app.name');
@endphp
<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="{{ $accent }}">
    <title>@yield('title', 'Impresiones') · {{ $brandName }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    {{-- Plain CSS on purpose: no Node/Vite build step needed on the shop PC. --}}
    <style>
        :root {
            --accent: {{ $accent }};
            --accent-hover: color-mix(in srgb, var(--accent) 82%, black);
            --accent-soft: color-mix(in srgb, var(--accent) 11%, white);
            --accent-line: color-mix(in srgb, var(--accent) 30%, white);
            --accent-ink: color-mix(in srgb, var(--accent) 62%, black);
            --bg: #F5F6F8; --surface: #FFFFFF; --subtle: #F9FAFB; --track: #F0F2F5;
            --ink: #141821; --ink-2: #4A5261; --muted: #5B6474;
            --line: #E3E6EB; --line-soft: #EEF0F3; --field: #C3C9D3;
            --ok: #11713E; --ok-bg: #E4F5EA; --warn: #8A5300; --warn-bg: #FFF2D9;
            --error: #B42318; --error-bg: #FDECEA;
            --radius: 12px;
        }
        * { box-sizing: border-box; }
        [hidden] { display: none !important; }
        body { margin: 0; background: var(--bg); color: var(--ink); font: 16px/1.5 'Plus Jakarta Sans', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; }
        a { color: var(--accent); }
        a:hover { color: var(--accent-hover); }
        h1, h2, h3 { margin: 0; line-height: 1.25; }
        h1 { font-size: 24px; font-weight: 800; letter-spacing: -0.01em; }
        h2 { font-size: 17px; font-weight: 800; }
        p { margin: 0; }
        .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
        .muted { color: var(--muted); }
        .hint { color: var(--muted); font-size: 13px; font-weight: 500; }
        .stack { display: flex; flex-direction: column; gap: 16px; }
        .row { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
        :focus-visible { outline: 3px solid var(--accent-line); outline-offset: 2px; }

        /* Header */
        .topbar { background: var(--surface); border-bottom: 1px solid var(--line); }
        .topbar-inner { max-width: 1200px; margin: 0 auto; padding: 12px 24px; display: flex; flex-wrap: wrap; align-items: center; gap: 16px; }
        .topbar-narrow .topbar-inner { max-width: 560px; padding: 14px 20px; }
        .brand { display: flex; align-items: center; gap: 10px; color: var(--ink); text-decoration: none; }
        .brand-mark { width: 38px; height: 38px; border-radius: 10px; background: var(--accent); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .brand-mark svg { width: 21px; height: 21px; }
        .brand-name { display: flex; flex-direction: column; line-height: 1.2; }
        .brand-name strong { font-size: 16px; font-weight: 700; }
        .brand-name span { font-size: 13px; color: var(--muted); }
        .nav { display: flex; flex-wrap: wrap; gap: 4px; flex-grow: 1; }
        .nav a { display: flex; align-items: center; min-height: 40px; padding: 0 14px; border-radius: 10px; color: var(--ink-2); font-size: 14px; font-weight: 600; text-decoration: none; }
        .nav a[aria-current="page"] { background: var(--accent-soft); color: var(--accent-ink); font-weight: 700; }
        .account { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; font-size: 14px; color: var(--muted); }
        .pill { display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border-radius: 999px; font-size: 13px; font-weight: 600; }
        .pill-on { background: var(--ok-bg); color: var(--ok); }
        .pill-off { background: var(--error-bg); color: var(--error); }
        .pill-warn { background: var(--warn-bg); color: var(--warn); }
        .pill-new { background: #E6EFFB; color: #1D4F91; }
        .standing { margin-left: 6px; padding: 2px 9px; font-size: 12px; vertical-align: 2px; white-space: nowrap; }
        .pill::before { content: ''; width: 8px; height: 8px; border-radius: 999px; background: currentColor; }

        /* Layout */
        .container { max-width: 1200px; margin: 0 auto; padding: 24px; }
        .container-narrow { max-width: 560px; margin: 0 auto; padding: 24px 20px 40px; }
        .card { background: var(--surface); border: 1px solid var(--line); border-radius: 16px; padding: 18px; }
        .split { display: flex; flex-wrap: wrap; gap: 24px; align-items: flex-start; }
        .split-main { flex: 999 1 560px; min-width: 0; }
        .split-side { flex: 1 1 340px; min-width: 0; }

        /* Forms */
        .field { display: flex; flex-direction: column; gap: 8px; }
        .field > label, .label { font-size: 14px; font-weight: 700; }
        .input, select.input { width: 100%; min-height: 48px; padding: 0 14px; border: 1px solid var(--field); border-radius: var(--radius); font: inherit; font-size: 16px; color: var(--ink); background: var(--surface); }
        .input-group { display: flex; align-items: stretch; border: 1px solid var(--field); border-radius: var(--radius); overflow: hidden; background: var(--surface); }
        .input-group:focus-within { outline: 3px solid var(--accent-line); outline-offset: 2px; }
        .input-group .input { border: 0; border-radius: 0; min-width: 0; flex-grow: 1; }
        .input-group .input:focus-visible { outline: none; }
        .addon { display: flex; align-items: center; padding: 0 12px; background: var(--bg); color: var(--muted); font-size: 15px; white-space: nowrap; }
        .addon:first-child { border-right: 1px solid var(--line); }
        .addon:last-child { border-left: 1px solid var(--line); }
        .error { color: var(--error); font-size: 13px; font-weight: 600; }
        .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .check { display: flex; align-items: center; gap: 10px; min-height: 44px; font-size: 15px; font-weight: 500; cursor: pointer; }
        .check input { width: 20px; height: 20px; margin: 0; accent-color: var(--accent); }

        .segmented { display: grid; grid-auto-columns: minmax(0, 1fr); grid-auto-flow: column; gap: 4px; padding: 4px; background: var(--track); border-radius: var(--radius); }
        .segmented label { position: relative; cursor: pointer; }
        .segmented input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
        .segmented span { display: flex; align-items: center; justify-content: center; min-height: 44px; padding: 0 8px; border-radius: 9px; font-size: 15px; font-weight: 600; color: var(--ink-2); text-align: center; }
        .segmented input:checked + span { background: var(--accent); color: #FFFFFF; font-weight: 700; box-shadow: 0 1px 3px rgba(20, 24, 33, .25); }
        .segmented input:focus-visible + span { outline: 3px solid var(--accent-line); }
        .segmented input:disabled + span { opacity: .45; cursor: not-allowed; }

        .stepper { display: inline-flex; align-items: center; border: 1px solid var(--field); border-radius: var(--radius); overflow: hidden; background: var(--surface); }
        .stepper button { width: 48px; height: 48px; border: 0; background: var(--bg); font: inherit; font-size: 20px; color: var(--ink); cursor: pointer; }
        .stepper input { width: 56px; height: 48px; border: 0; text-align: center; font: inherit; font-size: 17px; font-weight: 700; font-variant-numeric: tabular-nums; color: var(--ink); -moz-appearance: textfield; }
        .stepper input::-webkit-inner-spin-button, .stepper input::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }

        .dropzone { position: relative; display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 24px 16px; border: 2px dashed var(--field); border-radius: var(--radius); background: var(--subtle); text-align: center; cursor: pointer; }
        .dropzone input { position: absolute; inset: 0; opacity: 0; cursor: pointer; }
        .dropzone strong { font-size: 15px; }
        .dropzone.has-file { border-style: solid; border-color: var(--accent-line); background: var(--accent-soft); flex-direction: row; text-align: left; padding: 12px; }
        .file-icon { width: 40px; height: 48px; border-radius: 6px; background: var(--surface); border: 1px solid var(--line); display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 10px; font-weight: 800; color: var(--error); }
        .file-name { font-size: 14px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

        /* Buttons */
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 48px; padding: 0 20px; border: 0; border-radius: var(--radius); background: var(--accent); color: #FFFFFF; font: inherit; font-size: 15px; font-weight: 700; text-decoration: none; cursor: pointer; }
        .btn:hover { background: var(--accent-hover); color: #FFFFFF; }
        .btn:disabled { opacity: .6; cursor: wait; }
        .btn svg { width: 18px; height: 18px; }
        .btn-dark { background: var(--ink); }
        .btn-dark:hover { background: #000000; }
        .btn-outline { background: var(--surface); color: var(--ink); border: 1px solid var(--field); }
        .btn-outline:hover { background: var(--subtle); color: var(--ink); }
        .btn-ghost { background: transparent; color: var(--ink-2); }
        .btn-ghost:hover { background: var(--track); color: var(--ink); }
        .btn-block { width: 100%; min-height: 54px; font-size: 17px; border-radius: 14px; }
        .link-btn { border: 0; background: none; padding: 8px; font: inherit; font-size: 14px; font-weight: 600; color: var(--ink-2); cursor: pointer; }

        /* Feedback */
        .alert { padding: 12px 16px; border-radius: var(--radius); font-size: 15px; font-weight: 600; }
        .alert-ok { background: var(--ok-bg); color: var(--ok); }
        .alert-error { background: var(--error-bg); color: var(--error); }
        .alert-warn { background: var(--warn-bg); color: var(--warn); }
        .note { display: flex; gap: 12px; padding: 14px 16px; background: var(--accent-soft); border-radius: 14px; color: var(--accent-ink); font-size: 14px; line-height: 1.5; }
        .badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 13px; font-weight: 700; background: var(--track); color: var(--ink-2); white-space: nowrap; }
        .badge-printed { background: var(--ok-bg); color: var(--ok); }
        .badge-queued, .badge-printing { background: var(--warn-bg); color: var(--warn); }
        .badge-failed, .badge-cancelled, .badge-expired { background: var(--error-bg); color: var(--error); }
        .badge-ready { background: var(--accent-soft); color: var(--accent-ink); }

        /* Tables */
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th { text-align: left; padding: 10px 8px; font-size: 12px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; border-bottom: 1px solid var(--line); white-space: nowrap; }
        td { padding: 12px 8px; border-bottom: 1px solid var(--line-soft); vertical-align: top; }
        td.num { font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; }

        /* Dialog */
        dialog { width: min(540px, calc(100vw - 32px)); padding: 0; border: 0; border-radius: 20px; background: var(--surface); color: var(--ink); box-shadow: 0 24px 64px rgba(20, 24, 33, .28); }
        dialog::backdrop { background: rgba(20, 24, 33, .48); }
        .dialog-head { padding: 22px 24px 18px; display: flex; align-items: flex-start; gap: 16px; border-bottom: 1px solid var(--line); }
        .dialog-body { padding: 20px 24px; display: flex; flex-direction: column; gap: 18px; }
        .dialog-foot { padding: 16px 24px 22px; display: flex; justify-content: flex-end; gap: 10px; border-top: 1px solid var(--line); background: #FAFAFB; }
        .icon-btn { width: 44px; height: 44px; border: 0; border-radius: var(--radius); background: transparent; display: flex; align-items: center; justify-content: center; cursor: pointer; color: var(--ink-2); flex-shrink: 0; }
        .icon-btn:hover { background: var(--track); }
        /* Public pages: developer credit pinned under the content */
        body.has-credit { display: flex; flex-direction: column; min-height: 100vh; min-height: 100dvh; }
        body.has-credit > main { flex: 1 0 auto; width: 100%; }
        .credit { padding: 8px 20px 28px; text-align: center; font-size: 13px; font-weight: 500; color: var(--muted); }
        .credit a { color: var(--ink-2); font-weight: 700; text-decoration: underline; text-decoration-color: var(--field); text-underline-offset: 3px; border-radius: 4px; }
        .credit a:hover { color: var(--ink); text-decoration-color: currentColor; }
        .credit a:focus-visible { outline: 2px solid var(--ink-2); outline-offset: 3px; }
        .eyebrow { font-size: 12px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; }
    </style>
    @stack('styles')
</head>
<body @hasSection('public') class="has-credit" @endif>
    @yield('header')
    @yield('content')
    @hasSection('public')
        <footer class="credit">
            Desarrollado por <a href="https://allsytems.tech/?utm_source=impresiones&amp;utm_medium=credito" target="_blank" rel="noopener">All Systems</a>
        </footer>
    @endif
    @stack('scripts')
</body>
</html>
