@extends('legal.page')

@section('title', 'Aviso de privacidad')

@php
    $owner = config('privacy.owner');
    $email = config('privacy.email');
    $address = config('privacy.address');
    $fileDays = $business?->file_retention_days ?? 7;
    $purgeHours = config('whatsapp.purge_after_hours');
@endphp

@section('legal')
    <div class="legal-head">
        <h1>Aviso de privacidad</h1>
        <p>Qué datos guardamos cuando nos mandas archivos para imprimir, para qué los usamos y cómo pedir que los borremos.</p>
        <span class="legal-date">Actualizado el {{ config('privacy.updated_at') }}</span>
    </div>

    <dl class="brief" aria-label="Resumen">
        <div><dt>Qué guardamos</dt><dd>Tu celular, tu nombre de WhatsApp, los archivos que mandas y los datos de tu pedido.</dd></div>
        <div><dt>Para qué</dt><dd>Solo para cotizar, imprimir y entregarte tu pedido. Nunca para publicidad.</dd></div>
        <div><dt>Cuánto tiempo</dt><dd>Tus archivos se borran solos a los {{ $fileDays }} días.</dd></div>
        <div><dt>Para borrarlos</dt><dd>Escríbenos a <a href="mailto:{{ $email }}">{{ $email }}</a>.</dd></div>
    </dl>

    <section>
        <h2>Quién es responsable de tus datos</h2>
        <p>
            <strong>{{ $owner }}</strong>@if ($address), con domicilio en {{ $address }},@endif es responsable del uso y la protección de tus datos personales,
            conforme a la Ley Federal de Protección de Datos Personales en Posesión de los Particulares.
            Para cualquier duda escríbenos a <a href="mailto:{{ $email }}">{{ $email }}</a>.
        </p>
    </section>

    <section>
        <h2>Qué datos recabamos</h2>
        <p>Cuando nos mandas archivos por WhatsApp o desde nuestra página para enviar archivos, guardamos:</p>
        <ul>
            <li>Tu número de celular y el nombre de tu perfil de WhatsApp o el que escribas.</li>
            <li>Si te registras en el mostrador como invitado del asistente, tu nombre y tu celular, hasta que pidas que se borren.</li>
            <li>Los archivos que nos mandas para imprimir y los mensajes de la conversación con nuestro asistente.</li>
            <li>Los datos de tu pedido: folio, número de páginas, copias, color o blanco y negro, tipo de papel, precio y fechas.</li>
            <li>Si nos escribes desde uno de nuestros códigos QR, en qué material lo viste.</li>
            <li>Si pagas una traducción o un logo por transferencia, la foto del comprobante que nos mandas. Solo la usamos para encontrar tu depósito.</li>
        </ul>
        <p>No te pedimos datos sensibles, ni tus claves o números de tarjeta. Aun así, tus archivos pueden contenerlos; solo los usamos para imprimirlos.</p>
    </section>

    <section>
        <h2>Para qué los usamos</h2>
        <ul>
            <li>Cotizar tu impresión y mostrarte una vista previa antes de que confirmes.</li>
            <li>Imprimir tu pedido, cobrarlo en el mostrador y reimprimirlo si una hoja sale mal.</li>
            <li>Avisarte por WhatsApp cuando tu pedido está listo o si falta una respuesta tuya.</li>
            <li>Llevar las cuentas del negocio, como cuántas hojas imprimimos al mes.</li>
        </ul>
        <p>No usamos tus datos para publicidad ni para mandarte promociones.</p>
    </section>

    <section>
        <h2>Cuánto tiempo los guardamos</h2>
        <ul>
            <li>Los archivos que mandas se borran automáticamente a los <strong>{{ $fileDays }} días</strong>.</li>
            <li>Si no confirmas tu pedido, sus archivos se borran a las <strong>{{ $purgeHours }} horas</strong> de tu último mensaje.</li>
            <li>Si pides una traducción, el documento y su traducción se borran a los <strong>{{ $fileDays }} días</strong> de entregarla. El comprobante de tu transferencia se borra junto con los archivos de ese pedido.</li>
            <li>Los datos del pedido, sin tus archivos, se conservan para las cuentas del negocio hasta que pidas que se borren.</li>
        </ul>
    </section>

    <section>
        <h2>Con quién se comparten</h2>
        <p>No vendemos ni rentamos tus datos. Solo pasan por los servicios que necesitamos para atenderte:</p>
        <ul>
            <li><strong>WhatsApp (Meta Platforms)</strong>, por donde nos escribes y te contestamos.</li>
            <li><strong>Hostinger</strong>, donde está el servidor que guarda tus archivos y pedidos.</li>
            <li><strong>Claude (Anthropic)</strong>, solo si pides una traducción: ahí se sube tu documento para traducirlo. No les mandamos tu nombre ni tu celular, pero tu documento puede traerlos.</li>
            <li><strong>Mercado Pago</strong>, solo si pagas en línea una traducción o un logo. Tus datos de pago los captura Mercado Pago; nosotros no los vemos ni los guardamos.</li>
        </ul>
        <p>También los entregaríamos a una autoridad si la ley nos obliga.</p>
    </section>

    <section>
        <h2>Tus derechos</h2>
        <p>
            Puedes pedir en cualquier momento ver tus datos, corregirlos, que los borremos o que dejemos de usarlos
            (derechos ARCO), así como retirar tu consentimiento. Escríbenos a <a href="mailto:{{ $email }}">{{ $email }}</a>
            con tu número de celular y lo que necesitas. Te contestamos en un máximo de 20 días hábiles.
        </p>
        <p>Si quieres que borremos todo, sigue los pasos de <a href="{{ route('legal.data-deletion') }}">cómo borrar tus datos</a>.</p>
    </section>

    <section>
        <h2>Cambios a este aviso</h2>
        <p>Si cambiamos este aviso, publicaremos la versión nueva en esta misma página con su fecha de actualización.</p>
    </section>

    <p class="legal-foot">{{ $owner }}<br><a href="mailto:{{ $email }}">{{ $email }}</a></p>
@endsection
