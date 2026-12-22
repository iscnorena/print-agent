{{-- Who the bot offers a module to: off, only beta testers, everybody. --}}
<div class="module-level">
    <label for="module-{{ $module }}">{{ $label }}</label>
    <select id="module-{{ $module }}" class="input" name="modules[{{ $module }}]">
        @foreach (\App\Enums\ModuleLevel::cases() as $level)
            <option value="{{ $level->value }}" @selected(old("modules.{$module}", $editing->moduleLevel($module)->value) === $level->value)>{{ $level->label() }}</option>
        @endforeach
    </select>
    @error("modules.{$module}") <div class="error">{{ $message }}</div> @enderror
</div>
