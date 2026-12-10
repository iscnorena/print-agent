{{-- Whether this customer comes for their orders. $standing: from CustomerStandings, or null. --}}
@if ($standing)
    @php($kind = $standing['standing'])
    <span class="pill standing {{ match ($kind) { \App\Enums\CustomerStanding::New => 'pill-new', \App\Enums\CustomerStanding::Reliable => 'pill-on', \App\Enums\CustomerStanding::Sometimes => 'pill-warn', \App\Enums\CustomerStanding::Never => 'pill-off' } }}"
        title="{{ $kind === \App\Enums\CustomerStanding::New ? 'Primer pedido' : 'Ha recogido '.$standing['pickedUp'].' · dejó '.$standing['leftBehind'].' sin recoger' }}">{{ $kind->label() }}</span>
@endif
