{{-- Shown by form-scripts only when photos are chosen. --}}
<div class="field" data-photos-only hidden>
    <label for="{{ $inputId }}" @isset($small) style="font-size: 13px;" @endisset>Fotos por hoja</label>
    <select id="{{ $inputId }}" name="images_per_sheet" class="input">
        @foreach ([1, 2, 4, 6, 9, 10, 12, 16, 20] as $count)
            <option value="{{ $count }}" @selected((int) old('images_per_sheet', 1) === $count)>{{ $count === 1 ? '1 por hoja (completa)' : "{$count} por hoja" }}</option>
        @endforeach
    </select>
    <span class="hint">Salen completas, sin recortar.</span>
    @error('images_per_sheet') <div class="error">{{ $message }}</div> @enderror
</div>
