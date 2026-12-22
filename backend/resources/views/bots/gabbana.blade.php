{{-- "Gabbana Bot": the public page of the bot, linked from the shop's own site. Same colors, type and drawings as that site. --}}
@php
    $shopSite = 'https://papeleria-gabbana.allsytems.tech/';
    $number = preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '$1 $2 $3', $business->botNumber());
    $title = 'Gabbana Bot | Imprime por WhatsApp en Papelería Gabbana';
    $description = 'Manda tus archivos o fotos por WhatsApp, mira cómo quedan antes de imprimir y recógelos en la papelería, en Copala, Gro.';
    $days = $business->file_retention_days;
@endphp
<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <meta name="theme-color" content="#0A6C77">
    <link rel="canonical" href="{{ $business->url('/bot') }}">
    <link rel="icon" href="/gabbana-bot/gabbana-asomada.svg" type="image/svg+xml">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="es_MX">
    <meta property="og:url" content="{{ $business->url('/bot') }}">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:image" content="{{ $business->url('/gabbana-bot/og.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="preload" href="/gabbana-bot/fredoka.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/gabbana-bot/nunito.woff2" as="font" type="font/woff2" crossorigin>
    <style>
        @font-face { font-family: 'Fredoka'; font-weight: 400 700; font-display: swap; src: url('/gabbana-bot/fredoka.woff2') format('woff2'); }
        @font-face { font-family: 'Nunito'; font-weight: 400 800; font-display: swap; src: url('/gabbana-bot/nunito.woff2') format('woff2'); }
        :root { --teal: #0A6C77; --teal-light: #14808C; --pink: #F0277F; --magenta: #A8189C; --yellow: #FFC53D; --cream: #FFF6E9; --rose: #FFE6F6; --ink: #3A2320; --ink-2: #6B5149; --line: #EFD9BC; --heading: 'Fredoka', sans-serif; }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body { margin: 0; font: 400 1.05rem/1.6 'Nunito', sans-serif; color: var(--ink); background: #fff; -webkit-font-smoothing: antialiased; }
        h1, h2, h3 { font-family: var(--heading); font-weight: 600; line-height: 1.12; margin: 0; text-wrap: balance; }
        p, ol, ul, dl, dd { margin: 0; padding: 0; }
        ol, ul { list-style: none; }
        a { color: inherit; }
        a:focus-visible, summary:focus-visible { outline: 3px solid var(--pink); outline-offset: 3px; border-radius: 8px; }
        .wrap { width: 100%; max-width: 1080px; margin: 0 auto; padding: 0 24px; }

        .top { background: #fff; }
        .top .wrap { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding-block: 12px; }
        .top img { display: block; width: 104px; height: auto; }
        .top a { font-weight: 700; text-underline-offset: 4px; }

        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 10px; min-height: 56px; padding: 12px 26px; border-radius: 999px; background: #25D366; color: #10251A; font-weight: 800; font-size: 1.12rem; line-height: 1.2; text-decoration: none; transition: transform .15s ease; }
        .btn:hover { transform: translateY(-2px); }
        .btn svg { width: 24px; height: 24px; flex: none; }

        /* The cloth of her bow. */
        .dots { color: #fff; background: radial-gradient(circle, var(--teal-light) 9px, transparent 10px) 0 0 / 64px 64px, radial-gradient(circle, var(--teal-light) 9px, transparent 10px) 32px 32px / 64px 64px var(--teal); }
        .hero .wrap { display: grid; grid-template-columns: 1.1fr .9fr; gap: 56px; align-items: center; padding-block: 56px 84px; }
        .hero h1 { font-size: clamp(2.5rem, 5.4vw, 4rem); }
        .woof { display: block; width: fit-content; color: var(--yellow); font-size: 1.3em; font-weight: 700; transform: rotate(-3deg); transform-origin: left; margin-bottom: .12em; }
        .lead { font-size: 1.22rem; max-width: 30em; margin: 20px 0 28px; }
        .number { margin-top: 14px; }
        .invite { margin-top: 18px; padding: 12px 18px; border-radius: 18px; background: var(--yellow); color: var(--ink); font-weight: 700; max-width: 30em; }

        /* The chat, with Gabbana holding on to its edge. */
        .scene { position: relative; max-width: 390px; width: 100%; margin: 0 auto; padding-top: 158px; }
        .scene > img { position: absolute; z-index: 2; top: 0; left: 50%; width: 164px; height: auto; margin-left: -82px; }
        .chat { background: #EFE7DD; color: #1F2C24; border: 4px solid var(--ink); border-radius: 28px; padding: 40px 16px 20px; display: grid; gap: 9px; font-size: .98rem; line-height: 1.4; }
        .msg { width: fit-content; max-width: 86%; padding: 9px 13px; border-radius: 4px 16px 16px 16px; background: #fff; }
        .me { justify-self: end; background: #D8F8C6; border-radius: 16px 4px 16px 16px; }
        .file { display: flex; align-items: center; gap: 10px; font-weight: 700; }
        .file svg { width: 26px; height: 32px; flex: none; }
        .sheet { display: flex; gap: 12px; align-items: center; }
        .sheet svg { width: 62px; height: 80px; flex: none; }
        .keys { display: flex; gap: 6px; max-width: 86%; }
        .keys span { padding: 7px 16px; border-radius: 12px; background: #fff; color: #0B6B50; font-weight: 700; }
        @media (prefers-reduced-motion: no-preference) {
            .chat > * { animation: arrive .35s ease-out both; animation-delay: calc(var(--n) * .3s); }
            @keyframes arrive { from { opacity: 0; transform: translateY(10px) scale(.97); } }
        }

        .collar { height: 26px; background: linear-gradient(90deg, #fff 55%, transparent 0) 0 5px / 18px 2px repeat-x, linear-gradient(90deg, #fff 55%, transparent 0) 0 19px / 18px 2px repeat-x var(--pink); }

        section h2 { font-size: clamp(1.9rem, 4vw, 2.6rem); }
        .band { padding: 80px 0; }
        .steps { counter-reset: step; display: grid; grid-template-columns: repeat(3, 1fr); gap: 36px; margin-top: 36px; }
        .steps li { counter-increment: step; }
        .steps li::before { content: counter(step); display: grid; place-items: center; width: 56px; height: 56px; margin-bottom: 14px; border-radius: 50%; border: 4px solid var(--ink); background: var(--yellow); font: 700 1.5rem/1 var(--heading); }
        .steps h3, .extras dt { font: 600 1.28rem/1.2 var(--heading); margin-bottom: 6px; }
        .steps p, .extras dd, .soft { color: var(--ink-2); }

        .extras-band { background: var(--rose); }
        .extras-band .wrap { display: grid; grid-template-columns: .8fr 1.2fr; gap: 56px; align-items: start; }
        .extras-band .soft { margin-top: 14px; }
        .extras > div { padding: 20px 0; border-top: 2px solid #F3C4E3; }
        .extras > div:first-child { border-top: 0; padding-top: 0; }
        .say { display: inline-block; margin-top: 8px; padding: 5px 13px; border-radius: 14px 4px 14px 14px; background: #D8F8C6; color: #1F2C24; font-weight: 600; }

        .faq { max-width: 760px; }
        .faq h2 { margin-bottom: 20px; }
        .faq details { border-bottom: 2px solid var(--line); }
        .faq summary { display: flex; justify-content: space-between; gap: 16px; padding: 18px 0; font: 600 1.18rem/1.3 var(--heading); cursor: pointer; list-style: none; }
        .faq summary::-webkit-details-marker { display: none; }
        .faq summary::after { content: '+'; font-size: 1.6rem; line-height: 1; color: var(--magenta); }
        .faq details[open] summary::after { content: '−'; }
        .faq details p { padding-bottom: 20px; color: var(--ink-2); max-width: 62ch; }

        .last .wrap { display: grid; grid-template-columns: 1fr auto; gap: 48px; align-items: end; padding-top: 64px; }
        .last h2 { margin-bottom: 14px; }
        .last .copy { padding-bottom: 72px; }
        .last .copy p { max-width: 34em; margin-bottom: 24px; }
        .last img { display: block; width: 240px; height: auto; margin-bottom: -6px; }

        footer { background: var(--ink); color: #fff; font-size: .98rem; }
        footer .wrap { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px 28px; padding-block: 26px; }
        footer a { display: inline-block; padding: 6px 0; text-underline-offset: 4px; }

        @media (max-width: 820px) {
            .hero .wrap { grid-template-columns: 1fr; gap: 40px; padding-block: 36px 56px; }
            .steps { grid-template-columns: 1fr; gap: 26px; }
            .steps li { display: grid; grid-template-columns: 56px 1fr; column-gap: 18px; }
            .steps li::before { grid-row: span 2; }
            .extras-band .wrap { grid-template-columns: 1fr; gap: 32px; }
            .band { padding: 60px 0; }
            .last .wrap { grid-template-columns: 1fr; gap: 0; padding-top: 52px; }
            .last .copy { padding-bottom: 32px; }
            .last img { width: 180px; margin-inline: auto; }
        }
        @media (max-width: 480px) { .wrap { padding-inline: 18px; } .btn { width: 100%; } }
    </style>
</head>
<body>
@php
    $whatsapp = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.5 14.4c-.3-.1-1.7-.9-2-1-.3-.1-.5-.1-.7.1-.2.3-.8 1-.9 1.2-.2.2-.3.2-.6.1-.3-.1-1.3-.5-2.4-1.5-.9-.8-1.5-1.8-1.7-2.1-.2-.3 0-.5.1-.6.1-.1.3-.3.4-.5.1-.2.2-.3.3-.5.1-.2 0-.4 0-.5C10 9 9.4 7.6 9.2 7c-.2-.5-.4-.5-.6-.5h-.5c-.2 0-.5.1-.7.3-.3.3-1 1-1 2.4s1 2.8 1.2 3c.1.2 2.1 3.2 5 4.5.7.3 1.3.5 1.7.6.7.2 1.4.2 1.9.1.6-.1 1.7-.7 2-1.4.2-.6.2-1.1.2-1.2-.1-.1-.3-.2-.6-.3Z"/><path d="M12 2C6.5 2 2 6.5 2 12c0 1.8.5 3.5 1.3 5L2 22l5.2-1.3c1.4.8 3.1 1.2 4.8 1.2 5.5 0 10-4.5 10-10S17.5 2 12 2Zm0 18.1c-1.6 0-3.1-.4-4.4-1.2l-.3-.2-3.1.8.8-3-.2-.3C4 14.8 3.6 13.4 3.6 12c0-4.6 3.8-8.4 8.4-8.4s8.4 3.8 8.4 8.4-3.8 8.4-8.4 8.4Z"/></svg>';
@endphp
<header class="top">
    <div class="wrap">
        <a href="{{ $shopSite }}"><img src="/gabbana-bot/logo.svg" width="700" height="466" alt="Papelería Gabbana"></a>
        <a href="{{ $shopSite }}">Ir a la papelería</a>
    </div>
</header>

<main>
    <section class="hero dots">
        <div class="wrap">
            <div>
                <h1><span class="woof">¡Guau!</span> Soy Gabbana Bot y te ayudo a imprimir</h1>
                <p class="lead">Mándame tus archivos o tus fotos por WhatsApp. Te enseño cómo quedan antes de imprimirlos y pasas por ellos a la papelería.</p>
                <a class="btn" href="{{ $chat }}" target="_blank" rel="noopener">{!! $whatsapp !!}Escríbele a Gabbana Bot</a>
                <p class="number">WhatsApp {{ $number }}</p>
                @if ($business->guests_only)
                    <p class="invite">Por ahora atiendo solo a invitados. Pide tu código en el mostrador al hacer tu compra.</p>
                @endif
            </div>
            <div class="scene" role="img" aria-label="Ejemplo de chat: el cliente manda un PDF, elige blanco y negro, revisa la vista previa y confirma su pedido.">
                <img src="/gabbana-bot/gabbana-asomada.svg" width="280" height="296" alt="">
                <div class="chat" aria-hidden="true">
                    <div class="msg me file" style="--n:0"><svg viewBox="0 0 26 32"><path d="M3 1h13l8 8v19a3 3 0 0 1-3 3H3a2 2 0 0 1-2-2V3a2 2 0 0 1 2-2Z" fill="#F0277F"/><path d="M16 1v8h8" fill="#FFB3D3"/></svg>tarea-historia.pdf</div>
                    <div class="msg" style="--n:1">¿En blanco y negro o a color?</div>
                    <div class="msg me" style="--n:2">Blanco y negro</div>
                    <div class="msg sheet" style="--n:3">
                        <svg viewBox="0 0 62 80"><rect x="1" y="1" width="60" height="78" rx="3" fill="#fff" stroke="#9A9A9A" stroke-width="2"/><path d="M12 14h38" stroke="#444" stroke-width="5"/><path d="M10 26h42M10 33h42M10 40h30M10 66h42M10 72h24" stroke="#A9A9A9" stroke-width="2.500"/><rect x="10" y="46" width="42" height="14" fill="#D5D5D5"/></svg>
                        <span>Así queda tu hoja. ¿Confirmas tu pedido?</span>
                    </div>
                    <div class="keys" style="--n:4"><span>Confirmar</span><span>Cambiar</span></div>
                    <div class="msg me" style="--n:5">Confirmar</div>
                    <div class="msg" style="--n:6">Listo. Con tu folio pasas por tu pedido.</div>
                </div>
            </div>
        </div>
    </section>
    <div class="collar" aria-hidden="true"></div>

    <section class="band">
        <div class="wrap">
            <h2>Cómo pedir tus impresiones</h2>
            <ol class="steps">
                <li><h3>Manda tu archivo</h3><p>PDF, Word, Excel, PowerPoint, Publisher o fotos. Puedes mandar varios seguidos.</p></li>
                <li><h3>Revisa cómo queda</h3><p>Elige color, copias y cuántas fotos van por hoja. Recibes una vista previa antes de confirmar.</p></li>
                <li><h3>Pasa por tu pedido</h3><p>Confirma, guarda tu folio y dilo en el mostrador. Pagas al recoger.</p></li>
            </ol>
        </div>
    </section>

    @if ($extras !== [])
        <section class="band extras-band">
            <div class="wrap">
                <div>
                    <h2>Además de imprimir, te ayudo con esto</h2>
                    <p class="soft">Salúdame, elige tu papelería y escríbeme lo que necesitas con tus palabras.</p>
                </div>
                <dl class="extras">
                    @foreach ($extras as [$name, $what, $say])
                        <div><dt>{{ $name }}</dt><dd>{{ $what }}<br><span class="say">{{ $say }}</span></dd></div>
                    @endforeach
                </dl>
            </div>
        </section>
    @endif

    <section class="band">
        <div class="wrap">
            <div class="faq">
                <h2>Antes de escribirme</h2>
                <details><summary>¿Cuándo se imprime mi pedido?</summary><p>Tu pedido queda guardado con su folio y se imprime cuando llegas a la papelería.</p></details>
                <details><summary>¿Puedo escribir si está cerrado?</summary><p>Sí. Contesto a cualquier hora y dejo tu pedido listo para cuando abra la papelería.</p></details>
                <details><summary>¿Qué pasa con mis archivos?</summary><p>Se usan solo para tu pedido y se borran solos {{ $days === 1 ? 'al día' : "a los {$days} días" }}. Lee el <a href="{{ route('legal.privacy') }}">aviso de privacidad</a>.</p></details>
                @if ($business->humanChatLink() !== null)
                    <details><summary>¿Y si busco útiles o un regalo?</summary><p>De eso se encarga la papelería. <a href="{{ $business->humanChatLink() }}" target="_blank" rel="noopener">Escríbele por WhatsApp</a> y pregunta qué hay disponible.</p></details>
                @endif
            </div>
        </div>
    </section>

    <section class="last dots">
        <div class="wrap">
            <div class="copy">
                <h2>¿Qué te imprimo?</h2>
                <p>Gabbana le dio su nombre a la papelería. Ahora también te ayuda a imprimir.</p>
                <a class="btn" href="{{ $chat }}" target="_blank" rel="noopener">{!! $whatsapp !!}Escríbele a Gabbana Bot</a>
            </div>
            <img src="/gabbana-bot/gabbana-lapiz.svg" width="332" height="460" alt="Gabbana, una perrita shih tzu con moño turquesa y un lápiz en el hocico" loading="lazy">
        </div>
    </section>
</main>

<footer>
    <div class="wrap">
        <a href="{{ $shopSite }}">Papelería Gabbana, Copala, Gro.</a>
        <a href="{{ route('legal.privacy') }}">Aviso de privacidad</a>
    </div>
</footer>
</body>
</html>
