{{-- "Buscar imagen": a few free images from Pixabay, picked into the print form as photos. --}}
<div class="image-search" data-image-search data-url="{{ route('operator.print-jobs.images') }}">
    <div class="image-search-bar">
        <label for="image-q" class="sr-only">Buscar imagen</label>
        <input id="image-q" class="input" type="search" placeholder="Buscar imagen, ej. aparato digestivo" autocomplete="off" enterkeyhint="search" maxlength="100">
        <label for="image-type" class="sr-only">Tipo de imagen</label>
        <select id="image-type" class="input">
            <option value="ilustracion">Dibujos</option>
            <option value="foto">Fotos</option>
            <option value="todas">Todas</option>
        </select>
        <button type="button" class="btn btn-outline" data-image-go>Buscar</button>
    </div>
    <p class="hint" data-image-status role="status" aria-live="polite">Toca las que quieras imprimir; se suman como fotos. Imágenes libres de <a href="https://pixabay.com/" target="_blank" rel="noopener">Pixabay</a>, con búsqueda segura.</p>
    <div class="image-results" data-image-results></div>
    <div data-image-picked hidden></div>
</div>
<script>
    (() => {
        const box = document.querySelector('[data-image-search]');
        const form = box.closest('form');
        const query = box.querySelector('#image-q');
        const type = box.querySelector('#image-type');
        const go = box.querySelector('[data-image-go]');
        const status = box.querySelector('[data-image-status]');
        const results = box.querySelector('[data-image-results]');
        const picked = box.querySelector('[data-image-picked]');
        const credit = status.innerHTML;

        const isPicked = (id) => picked.querySelector(`input[value="${id}"]`) !== null;
        const toggle = (button) => {
            const id = button.dataset.id;
            if (isPicked(id)) {
                picked.querySelector(`input[value="${id}"]`).remove();
            } else {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'pixabay[]';
                input.value = id;
                picked.append(input);
            }
            button.setAttribute('aria-pressed', String(isPicked(id)));
            const count = picked.children.length;
            status.textContent = count === 0 ? '' : `${count} ${count === 1 ? 'imagen elegida' : 'imágenes elegidas'}. Se imprimen como fotos.`;
            if (count === 0) status.innerHTML = credit;
            form.dispatchEvent(new Event('picks-change'));
        };

        const search = async () => {
            const words = query.value.trim();
            if (!words) { query.focus(); return; }
            go.disabled = true;
            status.textContent = 'Buscando…';
            try {
                const response = await fetch(`${box.dataset.url}?${new URLSearchParams({ q: words, tipo: type.value })}`, { headers: { Accept: 'application/json' } });
                const data = await response.json();
                if (!response.ok) throw new Error(data.message || 'No se pudo buscar. Intenta otra vez.');
                results.replaceChildren(...data.results.map((hit) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'image-pick';
                    button.dataset.id = hit.id;
                    button.setAttribute('aria-pressed', String(isPicked(hit.id)));
                    button.title = `${hit.tags} · de ${hit.user} en Pixabay`;
                    const image = document.createElement('img');
                    image.src = hit.thumb;
                    image.alt = hit.tags;
                    image.loading = 'lazy';
                    button.append(image);
                    return button;
                }));
                if (data.results.length === 0) status.textContent = 'No hay imágenes para eso. Prueba con otras palabras o con «Todas».';
                else if (picked.children.length === 0) status.innerHTML = credit;
            } catch (error) {
                status.textContent = error.message;
            } finally {
                go.disabled = false;
            }
        };

        go.addEventListener('click', search);
        // Enter searches; it must not send the print form.
        query.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') { event.preventDefault(); search(); }
        });
        type.addEventListener('change', () => { if (query.value.trim()) search(); });
        results.addEventListener('click', (event) => {
            const button = event.target.closest('.image-pick');
            if (button) toggle(button);
        });
    })();
</script>
