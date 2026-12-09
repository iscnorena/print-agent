{{-- "Buscar imagen": the image bank first, then free images from Pixabay; picked ones print as photos. --}}
<div class="image-search" data-image-search data-url="{{ route('operator.print-jobs.images') }}">
    <div class="image-search-bar">
        <label for="image-q" class="sr-only">Buscar imagen</label>
        <input id="image-q" class="input" type="search" placeholder="Buscar imagen, ej. aparato digestivo" autocomplete="off" enterkeyhint="search" maxlength="100">
        <label for="image-type" class="sr-only">Tipo de imagen</label>
        <select id="image-type" class="input">
            <option value="illustration">Dibujos</option>
            <option value="photo">Fotos</option>
            <option value="all">Todas</option>
        </select>
        <button type="button" class="btn btn-outline" data-image-go>Buscar</button>
    </div>
    <p class="hint" data-image-status role="status" aria-live="polite"></p>
    <div class="image-results" data-image-results></div>
    <button type="button" class="link-btn" data-image-more hidden style="align-self: flex-start; color: var(--accent); font-weight: 700;">Buscar más</button>
    <p class="hint">Imágenes libres de <a href="https://pixabay.com/" target="_blank" rel="noopener">Pixabay</a> y retratos de <a href="https://commons.wikimedia.org/" target="_blank" rel="noopener">Wikimedia Commons</a>, con búsqueda segura. Las menos usadas esta semana salen primero.</p>
    <div data-image-picked hidden></div>
    <input type="hidden" name="image_query" data-image-query>
</div>
<script>
    (() => {
        const box = document.querySelector('[data-image-search]');
        const form = box.closest('form');
        const query = box.querySelector('#image-q');
        const type = box.querySelector('#image-type');
        const go = box.querySelector('[data-image-go]');
        const more = box.querySelector('[data-image-more]');
        const status = box.querySelector('[data-image-status]');
        const results = box.querySelector('[data-image-results]');
        const picked = box.querySelector('[data-image-picked]');
        const lastQuery = box.querySelector('[data-image-query]');
        let shown = [];

        const isPicked = (key) => picked.querySelector(`input[value="${key}"]`) !== null;
        const tellPicked = () => {
            const count = picked.children.length;
            status.textContent = count === 0 ? '' : `${count} ${count === 1 ? 'imagen elegida' : 'imágenes elegidas'}; se imprimen como fotos.`;
        };
        const toggle = (button) => {
            const key = button.dataset.key;
            if (isPicked(key)) {
                picked.querySelector(`input[value="${key}"]`).remove();
            } else {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'images[]';
                input.value = key;
                picked.append(input);
            }
            button.setAttribute('aria-pressed', String(isPicked(key)));
            tellPicked();
            form.dispatchEvent(new Event('picks-change'));
        };

        const search = async (again) => {
            const words = query.value.trim();
            if (!words) { query.focus(); return; }
            if (!again) shown = [];
            go.disabled = more.disabled = true;
            status.textContent = 'Buscando…';
            try {
                const params = new URLSearchParams({ q: words, type: type.value });
                shown.forEach((key) => params.append('exclude[]', key));
                const response = await fetch(`${box.dataset.url}?${params}`, { headers: { Accept: 'application/json' } });
                const data = await response.json();
                if (!response.ok) throw new Error(data.message || 'No se pudo buscar. Intenta otra vez.');
                lastQuery.value = words;
                shown.push(...data.results.map((hit) => hit.key));
                if (data.results.length === 0) {
                    status.textContent = again ? 'Ya no hay más imágenes para eso. Prueba con otras palabras.' : 'No hay imágenes para eso. Prueba con otras palabras o con «Todas».';
                    more.hidden = true;
                    return;
                }
                results.replaceChildren(...data.results.map((hit) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'image-pick';
                    button.dataset.key = hit.key;
                    button.setAttribute('aria-pressed', String(isPicked(hit.key)));
                    button.title = hit.tags;
                    const image = document.createElement('img');
                    image.src = hit.thumb;
                    image.alt = hit.tags;
                    image.loading = 'lazy';
                    button.append(image);
                    if (hit.uses > 0) {
                        const uses = document.createElement('span');
                        uses.className = 'image-uses';
                        uses.textContent = `${hit.uses} esta semana`;
                        button.append(uses);
                    }
                    return button;
                }));
                more.hidden = data.results.length < {{ \App\Services\Images\ImageBank::RESULTS }};
                tellPicked();
            } catch (error) {
                status.textContent = error.message;
            } finally {
                go.disabled = more.disabled = false;
            }
        };

        go.addEventListener('click', () => search(false));
        more.addEventListener('click', () => search(true));
        // Enter searches; it must not send the print form.
        query.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') { event.preventDefault(); search(false); }
        });
        type.addEventListener('change', () => { if (query.value.trim()) search(false); });
        results.addEventListener('click', (event) => {
            const button = event.target.closest('.image-pick');
            if (button) toggle(button);
        });
    })();
</script>
