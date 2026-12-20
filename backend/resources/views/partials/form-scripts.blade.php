<script>
    (() => {
        // One document or several photos: show what was chosen and only its options.
        const PHOTO = /\.(jpe?g|png|webp|hei[cf]|avif)$/i;
        const isPhoto = (file) => file.type.startsWith('image/') || PHOTO.test(file.name);
        const megabytes = (files) => files.reduce((sum, file) => sum + file.size, 0) / 1048576;
        // The server takes 25 MB per request; leave room for the rest of the form.
        const MAX_TOTAL_MB = 24;

        document.querySelectorAll('[data-dropzone]').forEach((zone) => {
            const input = zone.querySelector('input[type=file]');
            const form = input.form;
            const error = form.querySelector('[data-file-error]');
            const fail = (message) => {
                error.textContent = message;
                error.hidden = !message;
            };

            // Images picked in the counter image search count as photos.
            const picked = () => form.querySelectorAll('input[name="images[]"]').length;
            const problem = (files) => {
                if ((files.length > 1 || (files.length && picked())) && !files.every(isPhoto)) return 'Sube un documento a la vez, o varias fotos juntas.';
                if (files.length + picked() > Number(zone.dataset.maxFiles)) return `Sube máximo ${zone.dataset.maxFiles} fotos a la vez.`;
                if (files.some((file) => !isPhoto(file) && file.size > Number(zone.dataset.maxKb) * 1024)) return `El archivo pesa demasiado (máximo ${Math.floor(Number(zone.dataset.maxKb) / 1024)} MB).`;
                return '';
            };

            const refresh = () => {
                let files = [...input.files];
                const message = problem(files);
                fail(message);
                if (message) {
                    input.value = '';
                    files = [];
                }
                const photos = (files.length > 0 || picked() > 0) && files.every(isPhoto);
                input.required = picked() === 0;
                zone.classList.toggle('has-file', files.length > 0);
                zone.querySelector('[data-empty]').hidden = files.length > 0;
                zone.querySelector('[data-filled]').hidden = files.length === 0;
                form.querySelectorAll('[data-photos-only]').forEach((field) => { field.hidden = !photos; });
                form.querySelectorAll('[data-documents-only]').forEach((field) => { field.hidden = photos; });
                form.querySelector('[data-office-hint]').hidden = files.length === 0 || photos || /\.pdf$/i.test(files[0].name);
                if (!files.length) return;
                zone.querySelector('[data-file-icon]').textContent = photos ? 'FOTO' : (files[0].name.split('.').pop() || 'PDF').slice(0, 4).toUpperCase();
                zone.querySelector('[data-file-name]').textContent = files.length === 1 ? files[0].name : `${files.length} fotos`;
                zone.querySelector('[data-file-size]').textContent = megabytes(files).toFixed(1) + ' MB';
            };
            input.addEventListener('change', refresh);
            form.addEventListener('picks-change', refresh);
            // Going back in the browser may keep the chosen file.
            if (input.files.length) refresh();

            // Phone photos weigh 3-10 MB each; 2400 px prints sharp on a whole sheet.
            const shrink = async (file) => {
                if (!isPhoto(file) || file.size < 1500000) return file;
                try {
                    const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
                    const scale = Math.min(1, 2400 / Math.max(bitmap.width, bitmap.height));
                    const canvas = document.createElement('canvas');
                    canvas.width = Math.round(bitmap.width * scale);
                    canvas.height = Math.round(bitmap.height * scale);
                    const context = canvas.getContext('2d');
                    context.fillStyle = '#fff';
                    context.fillRect(0, 0, canvas.width, canvas.height);
                    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                    bitmap.close();
                    const blob = await new Promise((done) => canvas.toBlob(done, 'image/jpeg', 0.88));
                    if (!blob || blob.size >= file.size) return file;
                    return new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
                } catch (_) {
                    return file; // A format this browser cannot open (HEIC): the server converts it.
                }
            };

            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                const button = form.querySelector('button[type=submit]');
                if (button.disabled) return; // Double tap.
                const label = button.textContent;
                button.disabled = true;
                button.textContent = 'Enviando…';
                fail('');

                const files = [];
                for (const file of input.files) files.push(await shrink(file));
                if (megabytes(files) > MAX_TOTAL_MB) {
                    fail('Tus fotos pesan demasiado juntas. Envíalas en dos partes.');
                    button.disabled = false;
                    button.textContent = label;
                    return;
                }
                const chosen = new DataTransfer();
                files.forEach((file) => chosen.items.add(file));
                input.files = chosen.files;
                form.submit();
            });
        });

        // − / + buttons around a number input.
        document.addEventListener('click', (event) => {
            const button = event.target.closest('[data-stepper] [data-step]');
            if (!button) return;
            const input = button.parentElement.querySelector('input');
            const next = (parseInt(input.value, 10) || 1) + Number(button.dataset.step);
            input.value = Math.min(Number(input.max) || 100, Math.max(Number(input.min) || 1, next));
        });

        // Avoid sending twice on a double tap.
        document.querySelectorAll('form[data-once]').forEach((form) => {
            form.addEventListener('submit', () => {
                const button = form.querySelector('button[type=submit]') ?? (form.id ? document.querySelector(`button[form="${form.id}"]`) : null);
                if (!button) return;
                button.disabled = true;
                button.textContent = 'Enviando…';
            });
        });
    })();
</script>
