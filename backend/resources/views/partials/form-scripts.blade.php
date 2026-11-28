<script>
    (() => {
        // Show the chosen PDF's name and size inside its picker.
        document.querySelectorAll('[data-dropzone]').forEach((zone) => {
            const input = zone.querySelector('input[type=file]');
            input.addEventListener('change', () => {
                const file = input.files[0];
                zone.classList.toggle('has-file', Boolean(file));
                zone.querySelector('[data-empty]').hidden = Boolean(file);
                zone.querySelector('[data-filled]').hidden = !file;
                if (!file) return;
                zone.querySelector('[data-file-name]').textContent = file.name;
                zone.querySelector('[data-file-size]').textContent = (file.size / 1048576).toFixed(1) + ' MB';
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
        document.querySelectorAll('form[data-once], #upload-form').forEach((form) => {
            form.addEventListener('submit', () => {
                const button = form.querySelector('button[type=submit]');
                if (!button) return;
                button.disabled = true;
                button.textContent = 'Enviando…';
            });
        });
    })();
</script>
