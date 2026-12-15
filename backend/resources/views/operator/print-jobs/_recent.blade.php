@if ($recentOrders->isNotEmpty())
    <h3 class="eyebrow" style="margin: 4px 0 6px;">Pedidos de WhatsApp</h3>
    <div class="table-wrap" style="margin-bottom: 18px;">
        <table style="min-width: 720px;">
            <thead>
                <tr>
                    <th>Folio</th>
                    <th>Cliente</th>
                    <th>Archivos</th>
                    <th>Cobrado</th>
                    <th>Estado</th>
                    <th>Hora</th>
                    <th aria-label="Acciones"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($recentOrders as $order)
                    @php($status = $order->counterStatus())
                    @php($byHand = $order->location->defaultPrinter() === null)
                    <tr>
                        <td class="num">#{{ $order->folio }}</td>
                        <td>
                            {{ $order->customer?->profile_name ?: 'Sin nombre' }}
                            <div class="hint">{{ $order->customer?->formattedPhone() }}</div>
                        </td>
                        <td style="color: var(--ink-2); word-break: break-word;">
                            {{ implode(' · ', $order->filesSummary()) }}
                            <div class="hint">{{ $order->optionsSummary() }}@if ($order->paper_note) · papel {{ $order->paper_note }} @endif</div>
                        </td>
                        <td class="num">
                            {{ \App\Services\Orders\OrderQuote::money($order->amountToCharge()) }}
                            @if ($order->charged_total !== null && $order->business->showsPrices()) <div class="hint">cotizado {{ \App\Services\Orders\OrderQuote::money((float) $order->total) }}</div> @endif
                        </td>
                        <td>
                            <span class="badge badge-{{ $status->value }}">{{ $status->label() }}</span>
                            @if ($order->printJobs->whereNotNull('reprint_of_id')->isNotEmpty())
                                <div class="hint">Reimpreso</div>
                            @endif
                        </td>
                        <td class="muted" style="white-space: nowrap; font-variant-numeric: tabular-nums;">{{ $order->confirmed_at?->timezone(config('printing.display_timezone'))->format('d/m H:i') }}</td>
                        <td style="white-space: nowrap;">
                            @if ($order->files_deleted_at === null)
                                @if ($byHand)
                                    <a class="link-btn" style="color: var(--accent); font-weight: 700;" href="{{ route('operator.orders.open', $order) }}" target="_blank" rel="noopener">Abrir para imprimir</a>
                                @endif
                                <a class="link-btn" href="{{ route('operator.orders.download', $order) }}">Descargar</a>
                            @else
                                <span class="hint">Archivos borrados</span>
                            @endif
                            @if (! $byHand && $order->canBeReprinted())
                                <button type="button" class="link-btn js-reprint" style="color: var(--accent); font-weight: 700;"
                                    data-url="{{ route('operator.orders.reprint', $order) }}"
                                    data-folio="{{ $order->folio }}"
                                    data-oficio="{{ $order->printsOnOficio() ? 1 : 0 }}"
                                    data-files="{{ implode(' · ', $order->filesSummary()) }}"
                                    data-docs="{{ json_encode(\App\Services\Orders\OrderCounter::reprintChoices($order)) }}">Reimprimir</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <h3 class="eyebrow" style="margin: 4px 0 6px;">Página y mostrador</h3>
@endif

<div class="table-wrap">
    <table style="min-width: 720px;">
        <thead>
            <tr>
                <th>Folio</th>
                <th>Cliente</th>
                <th>Archivo</th>
                <th>Opciones</th>
                <th>Estado</th>
                <th>Hora</th>
                <th aria-label="Acciones"></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($recentJobs as $job)
                <tr>
                    <td class="num">
                        #{{ $job->folio ?? $job->id }}
                        @if ($job->reprintOf) <div class="hint">reimpresión de #{{ $job->reprintOf->folio ?? $job->reprintOf->id }}</div> @endif
                    </td>
                    <td>
                        @if ($job->customer)
                            {{ $job->customer->profile_name ?: 'Sin nombre' }}
                            <div class="hint">{{ $job->customer->formattedPhone() }}</div>
                        @else
                            <span class="muted">Mostrador</span>
                        @endif
                    </td>
                    <td style="color: var(--ink-2); word-break: break-word;">{{ $job->original_name }}</td>
                    <td style="color: var(--ink-2);">
                        {{ $job->optionsSummary() }}
                        @if ($job->printer) <div class="hint">{{ $job->printer->name }}</div> @endif
                    </td>
                    <td>
                        <span class="badge badge-{{ $job->status->value }}">{{ $job->status->label() }}</span>
                        @if ($job->error_message) <div class="error" style="margin-top: 4px;">{{ $job->error_message }}</div> @endif
                    </td>
                    <td class="muted" style="white-space: nowrap; font-variant-numeric: tabular-nums;">{{ $job->created_at->timezone(config('printing.display_timezone'))->format('d/m H:i') }}</td>
                    <td style="white-space: nowrap;">
                        @if ($job->pdf_path !== null)
                            <a class="link-btn" href="{{ route('operator.print-jobs.download', $job) }}">Descargar</a>
                        @endif
                        @if ($job->original_path !== null)
                            <a class="link-btn" href="{{ route('operator.print-jobs.download', [$job, 'original' => 1]) }}">Original</a>
                        @endif
                        @if ($job->canBeReprinted())
                            <button type="button" class="link-btn js-reprint" style="color: var(--accent); font-weight: 700;"
                                data-url="{{ route('operator.print-jobs.reprint', $job) }}"
                                data-folio="{{ $job->folio ?? $job->id }}"
                                data-oficio="{{ $job->paper === \App\Enums\Paper::Oficio ? 1 : 0 }}"
                                data-files="{{ $job->original_name }}"
                                data-docs="{{ json_encode(\App\Services\Orders\OrderCounter::reprintChoices($job)) }}">Reimprimir</button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">Todavía no hay trabajos.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
