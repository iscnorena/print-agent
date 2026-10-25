{{-- PDF picker: the real file input covers the box, so tapping anywhere opens it. --}}
<div class="dropzone" data-dropzone>
    <input id="{{ $inputId }}" type="file" name="file" accept="application/pdf,.pdf" required aria-describedby="{{ $inputId }}-hint">
    <span data-empty style="display: contents;">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#5B6474" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4"/><path d="m6 10 6-6 6 6"/><path d="M4 20h16"/></svg>
        <strong>{{ $prompt ?? 'Toca para elegir tu PDF' }}</strong>
        <span class="hint" id="{{ $inputId }}-hint">Máximo {{ intdiv(config('printing.max_upload_kb'), 1024) }} MB</span>
    </span>
    <span data-filled hidden style="display: contents;">
        <span class="file-icon" aria-hidden="true">PDF</span>
        <span style="display: flex; flex-direction: column; min-width: 0; flex-grow: 1;">
            <span class="file-name" data-file-name></span>
            <span class="hint" data-file-size></span>
        </span>
        <span style="font-size: 14px; font-weight: 700; color: var(--accent); padding: 0 6px;">Cambiar</span>
    </span>
</div>
