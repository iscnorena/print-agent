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
            </tr>
        </thead>
        <tbody>
            @forelse ($recentJobs as $job)
                <tr>
                    <td class="num">#{{ $job->folio ?? $job->id }}</td>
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
                </tr>
            @empty
                <tr><td colspan="6" class="muted">Todavía no hay trabajos.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
