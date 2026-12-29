@extends('layouts.admin')

@section('title', 'Dashboard | Almacenes al Costo')
@php($breadcrumbs = [['label' => 'Dashboard']])

@section('content')
    <x-shared.page-header title="Dashboard" subtitle="Bienvenido al espacio administrativo de Almacenes al Costo." />

    @if ($metrics === null)
        <p class="alert alert-info mb-0" role="note">
            Los indicadores del negocio están disponibles únicamente para administradores.
        </p>
    @else
        <div class="row g-3">
            <div class="col-md-6 col-xl-4">
                <article class="card metric-card h-100">
                    <div class="card-body">
                        <h2 class="h6 text-body-secondary">Ventas del mes</h2>
                        <p class="metric-card__value mb-1">$ {{ App\Support\Money::format($metrics['monthlySales']) }}</p>
                        <p class="small text-body-secondary mb-0">
                            Pedidos con pago confirmado en {{ $metrics['month'] }}.
                        </p>
                    </div>
                </article>
            </div>
            <div class="col-md-6 col-xl-4">
                <article class="card metric-card h-100">
                    <div class="card-body">
                        <h2 class="h6 text-body-secondary">Pedidos en validación</h2>
                        <p class="metric-card__value mb-1">{{ $metrics['validatingOrders'] }}</p>
                        <p class="small text-body-secondary mb-2">Comprobantes que esperan revisión.</p>
                        <a class="small" href="{{ route('admin.payments.index') }}">Revisar comprobantes</a>
                    </div>
                </article>
            </div>
            <div class="col-md-6 col-xl-4">
                <article class="card metric-card h-100">
                    <div class="card-body">
                        <h2 class="h6 text-body-secondary">Alertas de stock bajo</h2>
                        <p class="metric-card__value mb-1">{{ $metrics['stockAlerts'] }}</p>
                        <p class="small text-body-secondary mb-2">Productos en su stock mínimo o por debajo.</p>
                        <a class="small" href="{{ route('admin.inventory.alerts') }}">Ver alertas de inventario</a>
                    </div>
                </article>
            </div>
        </div>
    @endif
@endsection
