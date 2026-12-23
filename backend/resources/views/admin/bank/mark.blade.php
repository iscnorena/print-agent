{{-- One-tap state button. $action: PATCH address, $mark: reviewed|hidden|not_sheet, $on: what it changes to, $label, $class, $about. --}}
<form method="POST" action="{{ $action }}">
    @csrf
    @method('PATCH')
    <input type="hidden" name="mark" value="{{ $mark }}">
    <input type="hidden" name="on" value="{{ $on ? 1 : 0 }}">
    <button type="submit" class="{{ $class ?? '' }}" @isset($about) aria-label="{{ $label }}: {{ $about }}" @endisset>{{ $label }}</button>
</form>
