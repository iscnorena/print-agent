{{-- Header for logged-in staff. $active: "counter" | "pdf" | "translations" | "logos" | "cash" | "guests" | "reports" | "waste" | "admin" | "bank". --}}
<header class="topbar">
    <div class="topbar-inner">
        <span class="brand">
            <span class="brand-mark">@include('partials.printer-icon')</span>
            <span class="brand-name"><strong>{{ $business?->name ?? config('app.name') }}</strong></span>
        </span>
        <nav class="nav" aria-label="Principal">
            @if ($business && auth()->user()->isCashier())
                @foreach ($business->cashierMenus() as $menu)
                    <a href="{{ route($menu->route()) }}" @if ($active === $menu->value) aria-current="page" @endif>{{ $menu->label() }}</a>
                @endforeach
            @elseif ($business)
                <a href="{{ route('operator.print-jobs.index') }}" @if ($active === 'counter') aria-current="page" @endif>Mostrador</a>
                <a href="{{ route('operator.pdf-tools.index') }}" @if ($active === 'pdf') aria-current="page" @endif>PDF</a>
                @if ($business->translates() || $active === 'translations')
                    <a href="{{ route('operator.print-jobs.translations') }}" @if ($active === 'translations') aria-current="page" @endif>Traducciones</a>
                @endif
                @if ($active === 'logos' || $business->sellsLogos())
                    <a href="{{ route('operator.print-jobs.logos') }}" @if ($active === 'logos') aria-current="page" @endif>Logos</a>
                @endif
                <a href="{{ route('operator.print-jobs.cash') }}" @if ($active === 'cash') aria-current="page" @endif>Caja</a>
                @if ($active === 'guests' || $business->sender()->whatsapp_phone_number_id !== null)
                    <a href="{{ route('operator.print-jobs.guests') }}" @if ($active === 'guests') aria-current="page" @endif>Invitados</a>
                @endif
                <a href="{{ route('operator.print-jobs.reports') }}" @if ($active === 'reports') aria-current="page" @endif>Reportes</a>
                <a href="{{ route('operator.print-jobs.waste') }}" @if ($active === 'waste') aria-current="page" @endif>Merma</a>
                @if (auth()->user()->isSuperadmin())
                    <a href="{{ rtrim(config('app.url'), '/').route('admin.businesses.edit', $business, false) }}">Configuración</a>
                @endif
            @else
                <a href="{{ route('admin.businesses.index') }}" @if ($active === 'admin') aria-current="page" @endif>Negocios</a>
                <a href="{{ route('admin.bank.index') }}" @if ($active === 'bank') aria-current="page" @endif>Banco</a>
            @endif
        </nav>
        <div class="account">
            @foreach ($printers ?? [] as $printer)
                <span class="pill {{ $printer->isOnline() ? 'pill-on' : 'pill-off' }}">{{ $printer->name }} {{ $printer->isOnline() ? 'conectada' : 'sin conexión' }}</span>
            @endforeach
            <span>{{ auth()->user()->name }}</span>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="link-btn">Salir</button>
            </form>
        </div>
    </div>
</header>
