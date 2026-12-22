@extends('layouts.app')

@section('title', 'Logos animados')

@section('header')
    @include('partials.staff-header', ['active' => 'logos'])
@endsection

@push('styles')
    <style>
        .lg-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px 24px; }
        .lg-month { text-align: right; }
        .lg-month strong { display: block; font-size: 26px; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1.1; }
        .lg-group { display: flex; flex-direction: column; gap: 12px; }
        .lg-group > h2 { font-size: 18px; }
        .lg-group > h2 span { color: var(--muted); font-weight: 600; }
        .lg { display: grid; grid-template-columns: auto minmax(0, 1fr); background: var(--surface); border: 1px solid var(--line); border-radius: 10px; overflow: hidden; scroll-margin-top: 80px; }
        .lg:target { border-color: var(--accent); }
        .lg-videos { display: flex; gap: 8px; padding: 14px; background: var(--subtle); border-right: 1px solid var(--line-soft); }
        .lg-videos video { display: block; height: 200px; width: auto; max-width: 100%; border-radius: 6px; background: var(--surface); }
        .lg-body { display: flex; flex-direction: column; gap: 10px; padding: 14px 18px; min-width: 0; }
        .lg-top { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px 16px; }
        .lg-top h3 { font-size: 17px; }
        .lg-top span { font-size: 20px; font-weight: 800; font-variant-numeric: tabular-nums; }
        .lg-who { color: var(--ink-2); font-size: 14px; overflow-wrap: anywhere; }
        .lg-links { display: flex; flex-wrap: wrap; gap: 6px 16px; font-size: 14px; }
        .lg-foot { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; margin-top: auto; }
        .lg-foot form { margin: 0; }
        .lg-reason, .lg-pay { display: flex; flex: 1 1 280px; gap: 8px; min-width: 0; }
        .lg-reason input, .lg-pay input { flex: 1; min-width: 0; font-size: 14px; }
        @media (max-width: 720px) {
            .lg-month { text-align: left; }
            .lg { grid-template-columns: minmax(0, 1fr); }
            .lg-videos { border-right: 0; border-bottom: 1px solid var(--line-soft); }
            .lg-videos video { min-width: 0; }
        }
    </style>
@endpush

@section('content')
    @php
        $money = fn (float|string $amount): string => \App\Services\Orders\OrderQuote::money((float) $amount);
        $when = fn ($at): string => \App\Services\Translations\TranslationDesk::when($at);
    @endphp
    <main class="container stack" style="gap: 26px;">
        @if (session('status'))
            <div class="alert alert-ok" role="status">{{ session('status') }}</div>
        @endif

        <div class="lg-head">
            <div class="stack" style="gap: 4px;">
                <h1 style="font-size: 26px;">Logos animados</h1>
                <p class="muted">{{ $money($price) }} por logo, con video cuadrado y vertical.</p>
            </div>
            <p class="lg-month"><strong>{{ $money($monthTotal) }}</strong> <span class="hint">{{ $monthCount === 1 ? '1 pagado' : $monthCount.' pagados' }} este mes</span>@if ($monthWays !== '') <span class="hint" style="display: block;">{{ $monthWays }}</span> @endif</p>
        </div>

        @if (collect($groups)->every(fn ($group) => $group->isEmpty()))
            <div class="card" style="padding: 24px;">
                <h2 style="font-size: 18px;">Todavía no hay logos</h2>
                <p class="muted" style="margin-top: 6px;">Tus clientes los piden escribiendo <b>animar mi logo</b> al bot. Aquí aparecen cuando eligen una muestra o cuando una necesita que la revises.</p>
            </div>
        @endif

        @foreach ($groups as $title => $orders)
            @continue($orders->isEmpty())
            <section class="lg-group" aria-label="{{ $title }}">
                <h2>{{ $title }} <span>{{ $orders->count() }}</span></h2>
                @foreach ($orders as $order)
                    @php
                        $status = $order->status->value;
                        $kept = $order->files_deleted_at === null;
                        $review = $order->inReview();
                        $shown = $review ?? $order->finished() ?? $order->sample();
                        $videos = $kept && $shown ? array_filter($shown->videos()) : [];
                        $name = $order->folio ?? "Muestra {$review?->id}";
                        $animation = $order->animation ?? $shown?->animation;
                    @endphp
                    <article class="lg" id="l{{ $order->id }}">
                        <div class="lg-videos">
                            @forelse ($videos as $format => $path)
                                <video src="{{ route('operator.print-jobs.logos.video', [$order, $shown->id, $format]) }}" controls muted loop playsinline preload="metadata" aria-label="Video {{ $format }} de {{ $name }}"></video>
                            @empty
                                <span class="muted">{{ $kept ? 'Sin video.' : 'Los archivos ya se borraron.' }}</span>
                            @endforelse
                        </div>
                        <div class="lg-body">
                            <div class="lg-top">
                                <h3>{{ $name }}</h3>
                                @if ($order->price !== null) <span>{{ $money($order->price) }}</span> @endif
                            </div>
                            <p class="lg-who">
                                {{ $order->customer?->profile_name ?: 'Sin nombre' }}, {{ $order->customer?->formattedPhone() ?? 'sin celular' }}.
                                @if ($animation) {{ $animation->label() }}. @endif
                                @if ($order->business_id !== $business->id) Pedido en {{ $order->business->name }}. @endif
                                @if ($order->paid_at) Pagado {{ $order->paidViaText() }}. @endif
                                @if ($status === 'cancelled') <b>Cancelado.</b> @endif
                                @if ($order->delivered_at) Entregado {{ $when($order->delivered_at) }}. @endif
                            </p>
                            @if ($review)
                                <p class="alert alert-warn" style="margin: 0;">{{ $review->message ?: 'Revisa cómo quedó.' }}</p>
                            @endif
                            @if ($kept)
                                <div class="lg-links">
                                    @if ($order->logo_path) <a href="{{ route('operator.print-jobs.logos.original', $order) }}">Descargar logo</a> @endif
                                    @if ($shown?->is_final)
                                        @foreach ($videos as $format => $path)
                                            <a href="{{ route('operator.print-jobs.logos.video', [$order, $shown->id, $format]) }}?download=1">Descargar {{ $format }}</a>
                                        @endforeach
                                    @endif
                                </div>
                            @endif

                            @if ($kept && $order->receipt_path)
                                <p>
                                    <b>Comprobante de transferencia</b> <span class="muted">recibido {{ $when($order->receipt_at) }}</span>
                                    <a style="display: block;" href="{{ route('operator.print-jobs.logos.receipt', $order) }}" target="_blank" rel="noopener">Ver comprobante</a>
                                    @if ($status === 'chosen') <span class="hint" style="display: block;">Busca en tu banco un depósito de {{ $money($order->price ?? 0) }} con el concepto {{ $order->transferConcept() }} antes de marcarlo pagado.</span> @endif
                                </p>
                            @endif

                            <div class="lg-foot">
                                @if ($review)
                                    @if ($review->hasVideos())
                                        <form method="POST" action="{{ route('operator.print-jobs.logos.approve', $order) }}" data-once>
                                            @csrf
                                            <button type="submit" class="btn btn-dark">Mandar así</button>
                                        </form>
                                    @endif
                                    @if ($review->is_final)
                                        <form method="POST" action="{{ route('operator.print-jobs.logos.remake', $order) }}" data-once>
                                            @csrf
                                            <button type="submit" class="btn btn-outline">Hacerlo otra vez</button>
                                        </form>
                                    @else
                                        <form class="lg-reason" method="POST" action="{{ route('operator.print-jobs.logos.reject', $order) }}" data-once>
                                            @csrf
                                            <input class="input" name="reason" maxlength="200" required placeholder="Motivo para el cliente" aria-label="Motivo para el cliente">
                                            <button type="submit" class="btn btn-outline">Rechazar</button>
                                        </form>
                                    @endif
                                @elseif ($status === 'chosen')
                                    <form method="POST" action="{{ route('operator.print-jobs.logos.paid', $order) }}" data-once>
                                        @csrf
                                        <button type="submit" @class(['btn', $order->receipt_at ? 'btn-outline' : 'btn-dark'])>{{ $order->receipt_at || $order->provider->acceptsTransfers() ? 'Pagó en mostrador' : 'Ya pagó '.$money($order->price ?? 0) }}</button>
                                    </form>
                                    @if ($order->receipt_at || $order->provider->acceptsTransfers())
                                        <form method="POST" action="{{ route('operator.print-jobs.logos.paid', $order) }}" data-once onsubmit="return confirm('¿Ya viste el depósito de {{ $money($order->price ?? 0) }} en tu banco? Una foto se puede falsificar.')">
                                            @csrf
                                            <input type="hidden" name="via" value="transfer">
                                            <button type="submit" @class(['btn', $order->receipt_at ? 'btn-dark' : 'btn-outline'])>Pagó por transferencia</button>
                                        </form>
                                    @endif
                                    <form method="POST" action="{{ route('operator.print-jobs.logos.cancel', $order) }}" onsubmit="return confirm('¿Cancelar el logo {{ $order->folio }}?')">
                                        @csrf
                                        <button type="submit" class="link-btn">Cancelar</button>
                                    </form>
                                    @if ($order->hasLivePaymentLink())
                                        <div class="lg-pay">
                                            <input class="input" type="text" readonly value="{{ $order->payment_link }}" aria-label="Liga de pago">
                                            <button type="button" class="btn btn-outline" data-copy>Copiar liga</button>
                                        </div>
                                    @endif
                                @elseif ($status === 'paid' && $order->finished())
                                    @if ($order->noticeLink())
                                        <a class="btn btn-dark" href="{{ $order->noticeLink() }}" target="_blank" rel="noopener">Avisarle por WhatsApp</a>
                                    @endif
                                    <form method="POST" action="{{ route('operator.print-jobs.logos.delivered', $order) }}" data-once>
                                        @csrf
                                        <button type="submit" @class(['btn', $order->noticeLink() ? 'btn-outline' : 'btn-dark'])>Ya lo entregué</button>
                                    </form>
                                    <span class="hint">El bot todavía no ha podido mandárselo. {{ $order->noticeLink() ? 'Si tarda, avísale desde tu WhatsApp: cuando toque la liga del mensaje, le llega solo.' : 'Le llega cuando vuelva a escribirle al bot; también puedes descargar los videos y dárselos.' }}</span>
                                @elseif ($status === 'paid')
                                    <span class="hint">Se están haciendo los videos. Le llegan solos por WhatsApp.</span>
                                @endif
                            </div>
                            @error('reason', "logo{$order->id}") <div class="error">{{ $message }}</div> @enderror
                        </div>
                    </article>
                @endforeach
            </section>
        @endforeach
    </main>
    @include('partials.form-scripts')
    <script>
        document.querySelectorAll('[data-copy]').forEach((button) => {
            button.addEventListener('click', async () => {
                const input = button.previousElementSibling;
                input.select();
                try {
                    await navigator.clipboard.writeText(input.value);
                    button.textContent = 'Copiada';
                } catch { /* The text stays selected to copy by hand. */ }
            });
        });
    </script>
@endsection
