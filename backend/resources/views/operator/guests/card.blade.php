<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tarjeta de {{ $guest->name }} · {{ $business->name }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;700;800&display=swap" rel="stylesheet">
    {{-- The size of a bank card, to cut and keep in the wallet. --}}
    <style>
        @page { size: letter; margin: 15mm; }
        * { box-sizing: border-box; margin: 0; }
        body { font-family: 'Plus Jakarta Sans', system-ui, sans-serif; color: #141821; background: #F5F6F8; padding: 24px 16px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .sheet { display: flex; flex-direction: column; gap: 20px; align-items: center; }
        .cut { padding: 2mm; border: 1px dashed #8A93A3; background: #fff; max-width: 100%; }
        .card { width: 86mm; max-width: 100%; min-height: 54mm; border-radius: 3mm; overflow: hidden; display: grid; grid-template-columns: minmax(0, 1fr) 27mm; background: #fff; border: .4mm solid {{ $business->primary_color }}; }
        .left { background: {{ $business->primary_color }}; color: #fff; padding: 4.5mm; display: flex; flex-direction: column; justify-content: space-between; gap: 3mm; }
        .shop { font-weight: 700; font-size: 9pt; }
        .name { font-weight: 800; font-size: 14pt; line-height: 1.15; overflow-wrap: anywhere; }
        .small { font-size: 7.5pt; font-weight: 500; line-height: 1.35; }
        .code { display: inline-block; margin-top: 1mm; padding: 1.2mm 2mm; border-radius: 1.2mm; background: #fff; color: #141821; font-weight: 800; font-size: {{ strlen($guest->code) > 12 ? '11pt' : '13pt' }}; white-space: nowrap; }
        .right { padding: 3mm; display: flex; flex-direction: column; justify-content: center; gap: 2mm; text-align: center; }
        .right img { width: 100%; display: block; }
        .right b { font-size: 8pt; white-space: nowrap; }
        button { font: inherit; font-weight: 700; min-height: 48px; padding: 0 22px; border: 0; border-radius: 12px; background: #141821; color: #fff; cursor: pointer; }
        button:focus-visible { outline: 3px solid {{ $business->primary_color }}; outline-offset: 2px; }
        @media print { body { background: none; padding: 0; } .sheet { align-items: flex-start; } button { display: none; } }
    </style>
</head>
<body>
    <main class="sheet">
        <div class="cut">
            <div class="card">
                <div class="left">
                    <p class="shop">{{ $business->name }}</p>
                    <div>
                        <p class="small">Pase de invitado</p>
                        <p class="name">{{ $guest->name }}</p>
                    </div>
                    <div>
                        <p class="small">Tu código para el asistente de WhatsApp</p>
                        <p class="code">{{ $guest->code }}</p>
                        <p class="small" style="margin-top: 1mm;">Úsalo antes del {{ $guest->code_expires_at->copy()->timezone(config('printing.display_timezone'))->translatedFormat('j \d\e F') }}</p>
                    </div>
                </div>
                <div class="right">
                    @if ($qr)
                        <img src="{{ $qr }}" alt="QR que abre el chat del asistente">
                        <b>{{ substr($number, 0, 3).' '.substr($number, 3, 3).' '.substr($number, 6) }}</b>
                    @endif
                    <p class="small">{{ $qr ? 'Escanea, manda el saludo y escribe tu código' : 'Escríbele al asistente y manda tu código' }}</p>
                </div>
            </div>
        </div>
        <button type="button" onclick="window.print()">Imprimir</button>
    </main>
</body>
</html>
