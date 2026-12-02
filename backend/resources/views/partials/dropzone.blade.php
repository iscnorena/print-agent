{{-- File picker: the real file input covers the box, so tapping anywhere opens it.
     One document, or several photos; form-scripts checks the choice and shrinks big photos. --}}
@php
    $extensions = collect(\App\Enums\OrderFileKind::DOCUMENT_TYPES)->keys()
        ->merge(array_keys(\App\Enums\OrderFileKind::IMAGE_TYPES))
        ->map(fn (string $extension): string => ".{$extension}");
@endphp
<div class="dropzone" data-dropzone data-max-files="{{ \App\Http\Requests\PrintOptionsRequest::MAX_FILES }}" data-max-kb="{{ config('printing.max_upload_kb') }}">
    <input id="{{ $inputId }}" type="file" name="files[]" multiple accept=".pdf,application/pdf,{{ $extensions->implode(',') }},image/*" required aria-describedby="{{ $inputId }}-hint">
    <span data-empty style="display: contents;">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#5B6474" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4"/><path d="m6 10 6-6 6 6"/><path d="M4 20h16"/></svg>
        <strong>{{ $prompt ?? 'Toca para elegir tu archivo o tus fotos' }}</strong>
        <span class="hint" id="{{ $inputId }}-hint">PDF, Word, Excel, PowerPoint, Publisher (máximo {{ intdiv(config('printing.max_upload_kb'), 1024) }} MB) o hasta {{ \App\Http\Requests\PrintOptionsRequest::MAX_FILES }} fotos</span>
    </span>
    <span data-filled hidden style="display: contents;">
        <span class="file-icon" aria-hidden="true" data-file-icon>PDF</span>
        <span style="display: flex; flex-direction: column; min-width: 0; flex-grow: 1;">
            <span class="file-name" data-file-name></span>
            <span class="hint" data-file-size></span>
        </span>
        <span style="font-size: 14px; font-weight: 700; color: var(--accent); padding: 0 6px;">Cambiar</span>
    </span>
</div>
<div class="error" data-file-error role="alert" hidden></div>
<p class="hint" data-office-hint hidden>Al convertirlo a PDF algo puede moverse un poco. Si el formato es importante, mejor súbelo en PDF.</p>
