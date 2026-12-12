{{-- Review buttons of one item's page. $action: PATCH address, $item, $nextUrl: the next one not reviewed, or null. --}}
<div class="state">
    @if ($item->hidden_at)
        @include('admin.bank.mark', ['mark' => 'hidden', 'on' => false, 'label' => 'Volver a mostrar', 'class' => 'btn btn-dark'])
    @else
        @if ($item->reviewed_at === null)
            @include('admin.bank.mark', ['mark' => 'reviewed', 'on' => true, 'label' => 'Está bien', 'class' => 'btn btn-dark'])
        @else
            @include('admin.bank.mark', ['mark' => 'reviewed', 'on' => false, 'label' => 'Revisar otra vez', 'class' => 'btn btn-outline'])
        @endif
        @include('admin.bank.mark', ['mark' => 'hidden', 'on' => true, 'label' => 'Ocultar', 'class' => 'btn btn-outline'])
    @endif
    @if ($nextUrl)
        <a class="btn btn-ghost" href="{{ $nextUrl }}">Siguiente sin revisar</a>
    @endif
</div>
