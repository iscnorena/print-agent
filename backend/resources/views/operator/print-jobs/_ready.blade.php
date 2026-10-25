@forelse ($readyJobs as $job)
    <article class="card ready-card" data-search="{{ strtolower($job->folio.' '.$job->customer?->phone.' '.$job->customer?->profile_name) }}">
        <div class="ready-folio">
            <span class="eyebrow">Folio</span>
            <span>#{{ $job->folio }}</span>
        </div>
        <div class="ready-info">
            <span style="font-size: 15px; font-weight: 700;">
                {{ $job->customer?->profile_name ?: 'Sin nombre' }}
                @if ($job->customer?->phone) <span class="muted" style="font-weight: 500;">· {{ $job->customer->formattedPhone() }}</span> @endif
            </span>
            <span class="file-name" style="font-weight: 500; color: var(--ink-2);">{{ $job->original_name }}</span>
            <span class="hint">{{ $job->optionsSummary() }} · {{ $job->ready_at?->diffForHumans() }}</span>
        </div>
        <button type="button" class="btn js-queue"
            data-url="{{ route('operator.print-jobs.queue', $job) }}"
            data-folio="{{ $job->folio }}"
            data-customer="{{ trim(($job->customer?->profile_name ?: 'Sin nombre').' · '.$job->customer?->formattedPhone(), ' ·') }}"
            data-name="{{ $job->original_name }}"
            data-copies="{{ $job->copies }}"
            data-color="{{ $job->color ? 1 : 0 }}"
            data-duplex="{{ $job->duplex->value }}"
            data-pages="{{ $job->page_range }}">
            @include('partials.printer-icon')
            Imprimir
        </button>
    </article>
@empty
    <div class="card muted" style="text-align: center; padding: 28px;">No hay trabajos de clientes esperando.</div>
@endforelse
