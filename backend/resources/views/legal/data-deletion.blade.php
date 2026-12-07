@extends('legal.page')

@section('title', 'Borrar tus datos')

@php
    $owner = config('privacy.owner');
    $email = config('privacy.email');
    $fileDays = $business?->file_retention_days ?? 7;
@endphp

@section('legal')
    <div class="legal-head">
        <h1>Cómo borrar tus datos</h1>
        <p>Puedes pedir que borremos tu número, tus archivos y tus pedidos en cualquier momento.</p>
        <span class="legal-date">Actualizado el {{ config('privacy.updated_at') }}</span>
    </div>

    <section>
        <h2>Pide el borrado por correo</h2>
        <ol>
            <li>Escribe a <a href="mailto:{{ $email }}?subject=Borrar%20mis%20datos">{{ $email }}</a> con el asunto “Borrar mis datos”.</li>
            <li>Incluye el número de celular con el que nos escribiste, a 10 dígitos.</li>
            <li>Te confirmamos por correo cuando esté hecho, en un máximo de 20 días hábiles.</li>
        </ol>
    </section>

    <section>
        <h2>Qué se borra</h2>
        <ul>
            <li>Tu número de celular y tu nombre.</li>
            <li>Los archivos que nos mandaste, sus vistas previas y los mensajes con nuestro asistente.</li>
            <li>Tus pedidos y folios. Si tienes un pedido sin recoger, ya no podremos imprimirlo.</li>
        </ul>
        <p>Aunque no lo pidas, tus archivos se borran solos a los {{ $fileDays }} días.</p>
    </section>

    <section>
        <h2>Tus mensajes en WhatsApp</h2>
        <p>
            Borrar tus datos con nosotros no borra la conversación de tu teléfono. Para eso, borra el chat en tu WhatsApp.
            Más detalles en el <a href="{{ route('legal.privacy') }}">aviso de privacidad</a>.
        </p>
    </section>

    <p class="legal-foot">{{ $owner }}<br><a href="mailto:{{ $email }}">{{ $email }}</a></p>
@endsection
