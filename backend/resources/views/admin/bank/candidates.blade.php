@forelse ($candidates as $image)
    <button type="button" class="pick" data-id="{{ $image->id }}">
        <img class="whole" loading="lazy" src="{{ $image->adminUrl('thumb') }}" alt="{{ $image->tags }}">
    </button>
@empty
    <p class="muted" style="grid-column: 1 / -1;">No hay más imágenes de «{{ $search }}» en el banco. Prueba otra palabra o sube las tuyas en Imágenes.</p>
@endforelse
