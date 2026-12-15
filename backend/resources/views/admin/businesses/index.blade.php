@extends('layouts.app')

@section('title', 'Negocios')

@section('header')
    @include('partials.staff-header', ['active' => 'admin'])
@endsection

@section('content')
    <main class="container stack" style="gap: 20px;">
        @if (session('status'))
            <div class="alert alert-ok" role="status">{{ session('status') }}</div>
        @endif

        <div class="row" style="justify-content: space-between;">
            <div class="row" style="gap: 12px;">
                <h1>Negocios</h1>
                <span class="badge">Solo superadmin</span>
            </div>
            <a href="{{ route('admin.businesses.create') }}" class="btn">Nuevo negocio</a>
        </div>

        <section class="card" style="padding-bottom: 6px;">
            <div class="table-wrap">
                <table style="min-width: 720px;">
                    <thead>
                        <tr>
                            <th>Negocio</th>
                            <th>Dirección</th>
                            <th>Sucursales</th>
                            <th>Operadores</th>
                            <th>Estado</th>
                            <th><span class="sr-only">Acciones</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($businesses as $item)
                            <tr>
                                <td>
                                    <span class="row" style="gap: 10px; flex-wrap: nowrap;">
                                        <span style="width: 28px; height: 28px; border-radius: 8px; background: {{ $item->primary_color }}; flex-shrink: 0;" aria-hidden="true"></span>
                                        <span class="stack" style="gap: 0;">
                                            <strong>{{ $item->name }}</strong>
                                            <span class="hint">{{ $item->planEnum()->label() }}@if ($item->host) · bot de {{ $item->host->name }}@endif</span>
                                        </span>
                                    </span>
                                </td>
                                <td>
                                    @if ($item->isSupport())
                                        <span>Dentro de {{ parse_url($item->url(), PHP_URL_HOST) }}</span>
                                    @else
                                        <a href="{{ $item->url('/subir') }}" target="_blank" rel="noopener">{{ parse_url($item->url(), PHP_URL_HOST) }}</a>
                                    @endif
                                    @if ($item->custom_domain)
                                        <div class="hint">{{ $item->subdomain }}.{{ config('printing.base_domain') }}</div>
                                    @endif
                                </td>
                                <td class="num">{{ $item->locations_count }}</td>
                                <td class="num">{{ $item->users_count }}</td>
                                <td>
                                    <span class="badge {{ $item->is_active ? 'badge-printed' : 'badge-cancelled' }}">{{ $item->is_active ? 'Activo' : 'Inactivo' }}</span>
                                </td>
                                <td style="text-align: right; white-space: nowrap;">
                                    @if ($item->pickupLink() !== null)
                                        <a href="{{ route('admin.businesses.qr', $item) }}" style="font-weight: 700; text-decoration: none; margin-right: 14px;">Descargar QR</a>
                                    @endif
                                    <a href="{{ route('admin.businesses.edit', $item) }}" style="font-weight: 700; text-decoration: none;">Editar</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="muted">Todavía no hay negocios. Crea el primero.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </main>
@endsection
