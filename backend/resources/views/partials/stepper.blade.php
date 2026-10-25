<div class="stepper" role="group" aria-labelledby="{{ $labelledBy }}" data-stepper>
    <button type="button" aria-label="Menos copias" data-step="-1">−</button>
    <input id="{{ $inputId }}" type="number" name="copies" min="1" max="100" value="{{ $value }}" required aria-labelledby="{{ $labelledBy }}">
    <button type="button" aria-label="Más copias" data-step="1">+</button>
</div>
