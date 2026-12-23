@push('styles')
    <style>
        .bank-search { position: relative; }
        .bank-search svg { position: absolute; left: 18px; top: 50%; width: 22px; height: 22px; translate: 0 -50%; color: var(--muted); pointer-events: none; }
        .bank-search .input { min-height: 58px; padding-left: 52px; font-size: 18px; border-radius: 16px; }
        .tabs { display: flex; gap: 4px; overflow-x: auto; border-bottom: 1px solid var(--line); }
        .tabs a { display: flex; align-items: center; gap: 8px; min-height: 46px; padding: 0 14px; color: var(--ink-2); font-size: 15px; font-weight: 600; text-decoration: none; white-space: nowrap; border-bottom: 3px solid transparent; }
        .tabs a[aria-current="page"] { color: var(--ink); font-weight: 700; border-bottom-color: var(--accent); }
        .tabs b { font-size: 13px; font-variant-numeric: tabular-nums; color: var(--muted); }
        .filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
        .filters select.input { width: auto; min-height: 44px; font-size: 14px; font-weight: 600; padding-right: 8px; }
        .filters select.on { border-color: var(--accent); background: var(--accent-soft); }
        #results { transition: opacity .12s; }
        #results.loading { opacity: .5; }

        .shelf { display: grid; grid-template-columns: repeat(auto-fill, minmax(168px, 1fr)); gap: 14px; }
        .shelf-item { display: flex; flex-direction: column; background: var(--surface); border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
        .shelf-item > a { display: block; color: inherit; text-decoration: none; }
        .whole { display: block; width: 100%; aspect-ratio: 1; object-fit: contain; padding: 10px; background: #FFFFFF; }
        .shelf-text { padding: 8px 12px; font-size: 13px; line-height: 1.4; border-top: 1px solid var(--line-soft); }
        .shelf-text strong { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; min-height: 2.8em; font-weight: 600; }
        .shelf-text span { color: var(--muted); }
        .shelf-actions { display: flex; margin-top: auto; border-top: 1px solid var(--line-soft); }
        .shelf-actions form { flex: 1 1 0; }
        .shelf-actions a { display: grid; flex: 1 1 0; place-items: center; min-height: 44px; padding: 0 4px; font-size: 13px; font-weight: 700; text-align: center; text-decoration: none; color: var(--accent-ink); }
        .shelf-actions a:hover { background: var(--subtle); }
        .shelf-actions a + form button { border-left: 1px solid var(--line-soft); }
        .bank-tip { padding: 12px 16px; border-radius: 12px; background: var(--subtle); }
        .bank-tip a { font-weight: 700; }
        .shelf-actions button { width: 100%; min-height: 44px; padding: 0 4px; border: 0; background: none; font: inherit; font-size: 13px; font-weight: 700; color: var(--ink-2); cursor: pointer; }
        .shelf-actions button:hover { background: var(--subtle); color: var(--ink); }
        .shelf-actions form + form button { border-left: 1px solid var(--line-soft); }
        .shelf-actions .done { color: var(--ok); }

        .lines { display: flex; flex-direction: column; }
        .line { display: flex; gap: 16px; align-items: center; padding: 14px 0; border-bottom: 1px solid var(--line-soft); color: inherit; text-decoration: none; }
        .line:last-child { border-bottom: 0; }
        .line:hover strong { color: var(--accent-ink); }
        .line-picture { width: 64px; height: 76px; flex-shrink: 0; object-fit: contain; background: var(--track); border-radius: 8px; display: grid; place-items: center; font-size: 11px; font-weight: 600; text-align: center; color: var(--muted); }
        .line-text { min-width: 0; flex: 1 1 auto; }
        .line-text strong { font-size: 16px; }
        .line-text span { font-size: 14px; color: var(--muted); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .line-side { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; flex-shrink: 0; font-size: 13px; color: var(--muted); }
        .strip { display: grid; grid-template-columns: repeat(6, 64px); gap: 6px; }
        .strip img { width: 64px; height: 64px; object-fit: contain; background: #FFFFFF; border: 1px solid var(--line); border-radius: 8px; }

        .empty { padding: 48px 20px; text-align: center; color: var(--muted); }
        .pager { display: flex; justify-content: space-between; align-items: center; gap: 12px; font-size: 14px; color: var(--muted); }
        textarea.input { padding: 12px 14px; line-height: 1.6; resize: vertical; }
        details.add { border: 1px solid var(--line); border-radius: 16px; background: var(--surface); }
        details.add summary { padding: 14px 18px; font-size: 15px; font-weight: 700; cursor: pointer; }
        details.add > div { padding: 4px 18px 18px; }
        .state { display: flex; flex-wrap: wrap; gap: 8px; }
        .paper { width: 100%; display: block; background: #FFFFFF; border: 1px solid var(--line); box-shadow: 0 6px 20px rgba(20, 24, 33, .12); aspect-ratio: 8.5 / 11; }
        .undo { position: fixed; left: 50%; bottom: 20px; translate: -50% 0; z-index: 20; display: flex; align-items: center; gap: 14px; padding: 8px 8px 8px 18px; border-radius: 14px; background: var(--ink); color: #FFFFFF; font-size: 15px; font-weight: 600; white-space: nowrap; box-shadow: 0 8px 24px rgba(20, 24, 33, .3); }
        .undo[hidden] { display: none; }
        .undo button { min-height: 44px; padding: 0 14px; border: 0; border-radius: 10px; background: rgba(255, 255, 255, .16); color: inherit; font: inherit; font-weight: 700; cursor: pointer; }
        @media (max-width: 640px) {
            .shelf { grid-template-columns: 1fr 1fr; gap: 10px; }
            .tabs { gap: 0; scrollbar-width: none; }
            .tabs a { flex: 1 0 auto; justify-content: center; gap: 6px; padding: 0 8px; }
            .filters select.input { flex: 1 1 40%; min-width: 0; }
            .line.theme { flex-direction: column; align-items: stretch; gap: 10px; }
            .strip { grid-template-columns: repeat(6, 1fr); }
            .strip img { width: 100%; height: auto; aspect-ratio: 1; }
            .line { gap: 12px; }
            .line-side { font-size: 12px; }
        }
    </style>
@endpush
