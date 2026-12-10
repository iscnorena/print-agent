@foreach ($readyOrders as $order)
    <article class="card ready-card" data-search="{{ strtolower($order->folio.' '.$order->customer?->phone.' '.$order->customer?->profile_name) }}">
        <div class="ready-folio">
            <span class="eyebrow">Folio · WhatsApp</span>
            <span>#{{ $order->folio }}</span>
        </div>
        <div class="ready-info">
            <span style="font-size: 15px; font-weight: 700;">
                {{ $order->customer?->profile_name ?: 'Sin nombre' }}
                @if ($order->customer?->phone) <span class="muted" style="font-weight: 500;">· {{ $order->customer->formattedPhone() }}</span> @endif
                @include('operator.print-jobs._standing', ['standing' => $standings[$order->customer_id] ?? null])
            </span>
            <span class="file-name" style="font-weight: 500; color: var(--ink-2);">{{ implode(' · ', $order->filesSummary()) }}</span>
            <span class="hint">{{ $order->optionsSummary() }}</span>
            @include('operator.print-jobs._created', ['at' => $order->created_at])
            @if ($order->paper_note)
                <span class="paper-note">Papel {{ $order->paper_note }}: cobrar aparte</span>
            @endif
        </div>
        <div class="ready-total">
            <span class="eyebrow">Total</span>
            <span>{{ \App\Services\Orders\OrderQuote::money($order->amountToCharge()) }}</span>
        </div>
        <div class="row" style="gap: 8px;">
            <a class="btn btn-ghost" href="{{ route('operator.orders.download', $order) }}" title="Descargar los archivos para imprimirlos a mano">Descargar</a>
            <button type="button" class="btn js-charge"
                data-url="{{ route('operator.orders.charge', $order) }}"
                data-folio="{{ $order->folio }}"
                data-customer="{{ trim(($order->customer?->profile_name ?: 'Sin nombre').' · '.$order->customer?->formattedPhone(), ' ·') }}"
                data-files="{{ implode(' · ', $order->filesSummary()) }}"
                data-options="{{ $order->optionsSummary() }}"
                data-paper="{{ $order->paper_note }}"
                data-oficio="{{ ! $order->hasOficio() ? '' : (! $order->isAllOficio() ? 'mixed' : ($order->location->defaultPrinter()?->supportsOficio() ? 'choose' : 'old-agent')) }}"
                data-total="{{ number_format($order->amountToCharge(), 2, '.', '') }}"
                data-oficio-extra="{{ $order->oficioSurcharge() }}">
                @include('partials.printer-icon')
                Cobrar e imprimir
            </button>
        </div>
    </article>
@endforeach

@foreach ($readyJobs as $job)
    <article class="card ready-card" data-search="{{ strtolower($job->folio.' '.$job->customer?->phone.' '.$job->customer?->profile_name) }}">
        <div class="ready-folio">
            <span class="eyebrow">Folio</span>
            <span>#{{ $job->folio }}</span>
        </div>
        <div class="ready-info">
            <span style="font-size: 15px; font-weight: 700;">
                {{ $job->customer === null ? 'Mostrador' : ($job->customer->profile_name ?: 'Sin nombre') }}
                @if ($job->customer?->phone) <span class="muted" style="font-weight: 500;">· {{ $job->customer->formattedPhone() }}</span> @endif
                @include('operator.print-jobs._standing', ['standing' => $job->customer_id ? ($standings[$job->customer_id] ?? null) : null])
            </span>
            <span class="file-name" style="font-weight: 500; color: var(--ink-2);">{{ $job->original_name }}</span>
            <span class="hint">{{ $job->optionsSummary() }}{{ $job->total_pages ? ' · '.($job->total_pages === 1 ? '1 página' : $job->total_pages.' páginas') : '' }}</span>
            @include('operator.print-jobs._created', ['at' => $job->created_at])
        </div>
        @if (($total = $job->quote()) !== null)
            <div class="ready-total">
                <span class="eyebrow">Total</span>
                <span>{{ \App\Services\Orders\OrderQuote::money($total) }}</span>
            </div>
        @endif
        <div class="row" style="gap: 8px;">
        <a class="btn btn-ghost" href="{{ route('operator.print-jobs.download', $job) }}" title="Descargar el PDF para revisarlo">Descargar</a>
        @if ($job->original_path)
            <a class="btn btn-ghost" href="{{ route('operator.print-jobs.download', [$job, 'original' => 1]) }}" title="Descargar el archivo como lo mandó el cliente">Original</a>
        @endif
        <button type="button" class="btn js-queue" data-id="{{ $job->id }}"
            data-oficio="{{ $job->page_size !== \App\Enums\PaperSize::Oficio ? '' : (($job->printer ?? $job->location->defaultPrinter())?->supportsOficio() ? 'choose' : 'old-agent') }}"
            data-url="{{ route('operator.print-jobs.queue', $job) }}"
            data-folio="{{ $job->folio }}"
            data-customer="{{ trim(($job->customer === null ? 'Mostrador' : ($job->customer->profile_name ?: 'Sin nombre')).' · '.$job->customer?->formattedPhone(), ' ·') }}"
            data-name="{{ $job->original_name }}"
            data-copies="{{ $job->copies }}"
            data-color="{{ $job->color ? 1 : 0 }}"
            data-duplex="{{ $job->duplex->value }}"
            data-can-duplex="{{ ($job->printer ?? $job->location->defaultPrinter())?->supports_duplex ? 1 : 0 }}"
            data-pages="{{ $job->page_range }}"
            data-areas="{{ json_encode($job->page_color_areas) }}">
            @include('partials.printer-icon')
            Imprimir
        </button>
        </div>
    </article>
@endforeach

@if ($readyOrders->isEmpty() && $readyJobs->isEmpty())
    <div class="card muted" style="text-align: center; padding: 28px;">No hay trabajos de clientes esperando.</div>
@endif
