{{-- When a ready order or job came in, in the shop's time: "Creado el 3 de diciembre, 1:38 p. m. (hace 4 días)". --}}
@if ($at)
    @php($local = $at->copy()->timezone(config('printing.display_timezone'))->locale('es'))
    <time class="hint" datetime="{{ $at->toIso8601String() }}">Creado el {{ $local->translatedFormat('j \d\e F, g:i a') }} ({{ $local->diffForHumans() }})</time>
@endif
