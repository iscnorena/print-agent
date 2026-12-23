<div class="stack" style="gap: 16px;">
    <nav class="tabs" aria-label="Qué buscar">
        @foreach (\App\Http\Controllers\Admin\BankController::KINDS as $key => $label)
            <a href="{{ route('admin.bank.index', array_filter(['kind' => $key, 'q' => $search])) }}" @if ($kind === $key) aria-current="page" @endif>{{ $label }} <b>{{ number_format($counts[$key]) }}</b></a>
        @endforeach
    </nav>

    @if ($suggested > 0 && ($filters['status'] ?? '') === '' && $search === '')
        <p class="bank-tip">
            {{ $suggested === 1 ? 'Hay 1 imagen que piden mucho.' : "Hay {$suggested} imágenes que piden mucho." }}
            <a href="{{ route('admin.bank.index', ['status' => 'suggested']) }}">Ver si {{ $suggested === 1 ? 'es lámina escolar' : 'son láminas escolares' }}</a>
        </p>
    @endif

    @if ($items->isEmpty())
        <div class="empty">
            @if ($search !== '')
                Nada con «{{ $search }}». Prueba con menos palabras o quita filtros.
            @elseif (array_filter(\Illuminate\Support\Arr::only($filters, ['status', 'type', 'source'])) !== [])
                No hay ninguna con esos filtros.
            @else
                Todavía no hay nada aquí. Se va llenando con lo que piden los clientes.
            @endif
        </div>
    @elseif ($kind === 'images')
        <div class="shelf">
            @foreach ($items as $image)
                @php
                    $action = route('admin.bank.images.mark', $image);
                    $suggesting = ($filters['status'] ?? '') === 'suggested';
                    $askedAs = $suggesting ? $image->mostAskedAs() : null;
                @endphp
                <article class="shelf-item">
                    <a href="{{ route('admin.bank.images.edit', [$image, ...($suggesting ? ['sheet' => 1] : [])]) }}">
                        <img class="whole" loading="lazy" src="{{ $image->adminUrl('thumb') }}" alt="">
                        <div class="shelf-text">
                            <strong>{{ $image->tags }}</strong>
                            <span>{{ $image->uses_count === 1 ? 'Elegida 1 vez' : "Elegida {$image->uses_count} veces" }}{{ $image->asked_as ? ', lámina escolar' : '' }}{{ $askedAs ? ", sobre todo como «{$askedAs}»" : '' }}</span>
                        </div>
                    </a>
                    <div class="shelf-actions">
                        @if ($suggesting)
                            <a href="{{ route('admin.bank.images.edit', [$image, 'sheet' => 1]) }}">Es lámina</a>
                            @include('admin.bank.mark', ['mark' => 'not_sheet', 'on' => true, 'label' => 'No es lámina', 'class' => '', 'about' => $image->tags])
                        @elseif ($image->hidden_at)
                            @include('admin.bank.mark', ['mark' => 'hidden', 'on' => false, 'label' => 'Volver a mostrar', 'class' => '', 'about' => $image->tags])
                        @else
                            @include('admin.bank.mark', ['mark' => 'reviewed', 'on' => $image->reviewed_at === null, 'label' => $image->reviewed_at ? 'Revisada' : 'Está bien', 'class' => $image->reviewed_at ? 'done' : '', 'about' => $image->tags])
                            @include('admin.bank.mark', ['mark' => 'hidden', 'on' => true, 'label' => 'Ocultar', 'class' => '', 'about' => $image->tags])
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
        @php $pending = $items->getCollection()->whereNull('reviewed_at')->whereNull('hidden_at'); @endphp
        @if ($pending->count() > 1)
            <form method="POST" action="{{ route('admin.bank.images.review') }}">
                @csrf
                @method('PATCH')
                @foreach ($pending as $image)
                    <input type="hidden" name="ids[]" value="{{ $image->id }}">
                @endforeach
                <button type="submit" class="btn btn-outline">Están bien las {{ $pending->count() }} sin revisar de esta página</button>
            </form>
        @endif
    @elseif ($kind === 'topics')
        <section class="card" style="padding-block: 4px;">
            <div class="lines">
                @foreach ($items as $topic)
                    <a class="line" href="{{ route('admin.bank.topics.edit', $topic) }}">
                        @if ($topic->image_path)
                            <img class="line-picture" loading="lazy" src="{{ $topic->adminUrl('thumb') }}" alt="">
                        @else
                            <span class="line-picture">Sin retrato</span>
                        @endif
                        <span class="line-text">
                            <strong>{{ $topic->title }}</strong>
                            <span>{{ \Illuminate\Support\Str::limit(collect($topic->blocks)->firstWhere(0, 'p')[1] ?? '', 260) }}</span>
                        </span>
                        <span class="line-side">
                            @if ($topic->hidden_at)
                                <span class="badge badge-cancelled">Oculta</span>
                            @elseif ($topic->reviewed_at === null)
                                <span class="badge badge-queued">Sin revisar</span>
                            @else
                                <span class="badge badge-printed">Revisada</span>
                            @endif
                            @if ($topic->edited_at)
                                <span>Editada</span>
                            @endif
                            <span>{{ $topic->times_used === 1 ? 'Pedida 1 vez' : "Pedida {$topic->times_used} veces" }}</span>
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @else
        <section class="card" style="padding-block: 4px;">
            <div class="lines">
                @foreach ($items as $topic)
                    <a class="line theme" href="{{ route('admin.bank.searches.edit', $topic) }}">
                        <span class="line-text">
                            <strong>{{ $topic->label ?? $topic->words }}</strong>
                            <span>{{ $topic->edited_at ? 'Elegidas por ti' : 'Las que encontró el bot' }}</span>
                        </span>
                        <span class="strip">
                            @foreach ($topic->bank_image_ids as $id)
                                @if ($image = $images[$id] ?? null)
                                    <img loading="lazy" src="{{ $image->adminUrl('thumb') }}" alt="" @if ($image->hidden_at) style="opacity: .3;" title="Oculta" @endif>
                                @endif
                            @endforeach
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if ($items->hasPages())
        <nav class="pager" aria-label="Páginas">
            @if ($items->onFirstPage()) <span></span> @else <a class="btn btn-outline" href="{{ $items->previousPageUrl() }}">Anteriores</a> @endif
            <span>Página {{ $items->currentPage() }} de {{ $items->lastPage() }}</span>
            @if ($items->hasMorePages()) <a class="btn btn-outline" href="{{ $items->nextPageUrl() }}">Siguientes</a> @else <span></span> @endif
        </nav>
    @endif
</div>
