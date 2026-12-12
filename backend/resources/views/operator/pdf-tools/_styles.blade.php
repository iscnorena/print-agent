@push('styles')
    <style>
        .tools-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; }
        .tools-switch { display: flex; flex-wrap: wrap; gap: 6px; }
        .tools-switch a { display: inline-flex; align-items: center; gap: 8px; min-height: 42px; padding: 0 16px; border: 1px solid var(--line); border-radius: 999px; color: var(--ink-2); text-decoration: none; font-weight: 700; font-size: 15px; }
        .tools-switch a[aria-current] { border-color: var(--accent); background: var(--accent-soft); color: var(--accent-ink); }
        .tools-switch svg { flex-shrink: 0; }
        .tool { max-width: 640px; padding: 22px; gap: 18px; }
        .tool h2 { font-size: 19px; }
        .file-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; counter-reset: file; }
        .file-list li { counter-increment: file; display: grid; grid-template-columns: 30px minmax(0, 1fr) auto; align-items: center; gap: 10px; padding: 8px 8px 8px 10px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface); }
        .file-list li::before { content: counter(file); display: grid; place-items: center; width: 30px; height: 30px; border-radius: 8px; background: var(--subtle); font-weight: 800; font-size: 14px; font-variant-numeric: tabular-nums; }
        .file-list .file-name { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; white-space: normal; overflow-wrap: anywhere; font-weight: 600; font-size: 15px; line-height: 1.3; }
        .file-list .moves { display: flex; gap: 4px; }
        .icon-btn { display: grid; place-items: center; width: 40px; height: 40px; border: 1px solid var(--field); border-radius: 10px; background: var(--surface); color: var(--ink); cursor: pointer; }
        .icon-btn:hover { background: var(--subtle); }
        .icon-btn:disabled { opacity: .35; cursor: default; }
        .icon-btn:focus-visible { outline: 3px solid var(--accent-line); outline-offset: 2px; }
        .choice { display: grid; gap: 8px; }
        .choice label { display: flex; gap: 12px; align-items: flex-start; padding: 12px 14px; border: 1px solid var(--line); border-radius: 12px; cursor: pointer; }
        .choice label:has(input:checked) { border-color: var(--accent); background: var(--accent-soft); }
        .choice input { margin-top: 3px; accent-color: var(--accent); width: 18px; height: 18px; flex-shrink: 0; }
        .choice b { display: block; font-size: 15px; }
        .choice span span { color: var(--muted); font-size: 14px; }

        /* Where the number goes, drawn on a small sheet. */
        .positions { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; border: 0; padding: 0; margin: 0; }
        .positions label { position: relative; display: grid; justify-items: center; align-content: start; gap: 10px; padding: 14px 8px 12px; border: 1px solid var(--line); border-radius: 12px; cursor: pointer; text-align: center; font-size: 14px; font-weight: 700; line-height: 1.25; }
        .positions label:has(input:checked) { border-color: var(--accent); background: var(--accent-soft); }
        .positions label:has(input:focus-visible) { outline: 3px solid var(--accent-line); outline-offset: 2px; }
        .positions input { position: absolute; opacity: 0; }
        .positions svg { display: block; background: #FFFFFF; box-shadow: 0 0 0 1px rgba(20, 24, 33, .14), 0 3px 8px rgba(20, 24, 33, .12); }

        /* Pages as sheets of paper: what you see is what prints. */
        .sheets { display: grid; grid-template-columns: repeat(auto-fill, minmax(118px, 1fr)); gap: 22px 16px; }
        .sheet { display: flex; flex-direction: column; align-items: center; gap: 8px; padding: 0; border: 0; background: none; cursor: pointer; font: inherit; color: inherit; }
        .sheet-frame { display: grid; place-items: center; width: 118px; height: 118px; }
        .sheet img { display: block; max-width: 100px; max-height: 112px; background: #FFFFFF; box-shadow: 0 0 0 1px rgba(20, 24, 33, .14), 0 3px 8px rgba(20, 24, 33, .12); transition: transform .28s cubic-bezier(.3, .7, .3, 1); }
        .sheet:focus-visible { outline: none; }
        .sheet:focus-visible .sheet-frame { outline: 3px solid var(--accent-line); outline-offset: 2px; border-radius: 10px; }
        .sheet-label { display: flex; align-items: center; gap: 6px; font-size: 14px; font-weight: 700; font-variant-numeric: tabular-nums; }
        .sheet-turn { display: none; padding: 1px 7px; border-radius: 999px; background: var(--accent); color: #FFFFFF; font-size: 12px; }
        .sheet[data-angle]:not([data-angle="0"]) .sheet-turn { display: inline-block; }
        .sheet[data-angle]:not([data-angle="0"]) img { box-shadow: 0 0 0 2px var(--accent), 0 3px 8px rgba(20, 24, 33, .12); }
        .rotate-bar { position: sticky; bottom: 0; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 12px 0; background: linear-gradient(to top, var(--bg) 70%, transparent); }
        .rotate-bar .spacer { flex-grow: 1; }

        .result { display: grid; grid-template-columns: 180px minmax(0, 1fr); gap: 22px; align-items: start; }
        .result-sheet { display: grid; place-items: center; padding: 18px; border-radius: 16px; background: var(--subtle); }
        .result-sheet img { display: block; max-width: 140px; max-height: 180px; background: #FFFFFF; box-shadow: 0 0 0 1px rgba(20, 24, 33, .14), 0 6px 16px rgba(20, 24, 33, .14); }
        .result-sheet a { display: grid; justify-items: center; gap: 12px; color: var(--ink-2); font-weight: 700; font-size: 14px; }
        .result-sheet a:focus-visible { outline: 3px solid var(--accent-line); outline-offset: 4px; border-radius: 8px; }
        .result-name { font-size: 20px; font-weight: 800; overflow-wrap: anywhere; line-height: 1.25; }
        @media (max-width: 620px) {
            .result { grid-template-columns: 1fr; }
            .result-sheet img { max-width: 120px; max-height: 150px; }
            .tool { padding: 18px; }
            .file-list li { grid-template-columns: 26px minmax(0, 1fr) auto; gap: 8px; padding: 6px; }
            .file-list li::before { width: 26px; height: 26px; }
            .file-list .moves .icon-btn { width: 36px; }
            .sheets { grid-template-columns: repeat(auto-fill, minmax(96px, 1fr)); gap: 18px 10px; }
            .sheet-frame { width: 96px; height: 96px; }
            .sheet img { max-width: 80px; max-height: 92px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .sheet img { transition: none; }
        }
    </style>
@endpush
