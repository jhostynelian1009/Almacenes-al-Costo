@extends('layouts.admin')

@section('title', 'Pedidos')

@php
    $breadcrumbs = [['label' => 'Pedidos']];
    $statusClasses = [
        'pending_payment' => 'text-bg-warning',
        'validating' => 'text-bg-info',
        'paid' => 'text-bg-primary',
        'approved' => 'text-bg-success',
        'preparing' => 'text-bg-primary',
        'shipped' => 'text-bg-info',
        'delivered' => 'text-bg-success',
        'canceled' => 'text-bg-danger',
    ];
@endphp

@section('content')
    <x-shared.page-header
        title="Pedidos"
        subtitle="Consulta y filtra los pedidos registrados en la tienda."
    />

    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <form method="GET" action="{{ route('admin.orders.index') }}" class="row g-3 align-items-end" novalidate>
                <div class="col-12 col-md-4 col-lg-3">
                    <label for="order-search" class="form-label">Buscar</label>
                    <input
                        type="search"
                        id="order-search"
                        name="q"
                        value="{{ is_string(old('q')) ? old('q') : $filters['q'] }}"
                        maxlength="100"
                        class="form-control @error('q') is-invalid @enderror"
                        placeholder="Referencia, cliente, correo o cédula/RUC"
                    >
                    @error('q')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="col-12 col-sm-6 col-md-4 col-lg-2">
                    <label for="order-status" class="form-label">Estado</label>
                    <select
                        id="order-status"
                        name="status"
                        class="form-select @error('status') is-invalid @enderror"
                    >
                        <option value="">Todos</option>
                        @foreach ($statusOptions as $value => $label)
                            <option value="{{ $value }}" @selected(old('status', $filters['status']) === $value)>
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>
                    @error('status')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="col-12 col-sm-6 col-md-4 col-lg-2">
                    <label for="order-delivery-method" class="form-label">Entrega</label>
                    <select
                        id="order-delivery-method"
                        name="delivery_method"
                        class="form-select @error('delivery_method') is-invalid @enderror"
                    >
                        <option value="">Todos</option>
                        @foreach ($deliveryMethodOptions as $value => $label)
                            <option value="{{ $value }}" @selected(old('delivery_method', $filters['delivery_method']) === $value)>
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>
                    @error('delivery_method')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="col-12 col-sm-6 col-md-4 col-lg-2">
                    <label for="order-date-from" class="form-label">Desde</label>
                    <input
                        type="date"
                        id="order-date-from"
                        name="date_from"
                        value="{{ is_string(old('date_from')) ? old('date_from') : $filters['date_from'] }}"
                        class="form-control @error('date_from') is-invalid @enderror"
                    >
                    @error('date_from')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="col-12 col-sm-6 col-md-4 col-lg-2">
                    <label for="order-date-to" class="form-label">Hasta</label>
                    <input
                        type="date"
                        id="order-date-to"
                        name="date_to"
                        value="{{ is_string(old('date_to')) ? old('date_to') : $filters['date_to'] }}"
                        class="form-control @error('date_to') is-invalid @enderror"
                    >
                    @error('date_to')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="col-12 col-md-4 col-lg-auto d-flex gap-2">
                    <button type="submit" class="btn btn-primary">Filtrar</button>
                    @if ($hasFilters)
                        <a href="{{ route('admin.orders.index') }}" class="btn btn-outline-secondary">Limpiar</a>
                    @endif
                </div>
            </form>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="card-body p-0">
            @if ($orders->isEmpty())
                <div class="p-4 text-center" role="status">
                    @if ($hasFilters)
                        <h2 class="h5">No se encontraron pedidos con los filtros aplicados</h2>
                        <p class="text-body-secondary mb-3">
                            Prueba con otros términos de búsqueda o limpia los filtros para ver todos los pedidos.
                        </p>
                        <a href="{{ route('admin.orders.index') }}" class="btn btn-outline-primary btn-sm">
                            Limpiar filtros
                        </a>
                    @else
                        <h2 class="h5">No hay pedidos registrados</h2>
                        <p class="text-body-secondary mb-0">
                            Cuando los clientes completen un checkout, los pedidos aparecerán aquí.
                        </p>
                    @endif
                </div>
            @else
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Número de pedido</th>
                                <th scope="col">Cliente</th>
                                <th scope="col">Fecha de creación</th>
                                <th scope="col">Estado</th>
                                <th scope="col">Método de entrega</th>
                                <th scope="col" class="text-end">Total</th>
                                <th scope="col" class="text-end">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($orders as $order)
                                <tr>
                                    <th scope="row">
                                        <code>{{ $order->reference }}</code>
                                    </th>
                                    <td>
                                        <div>{{ $order->customer_name }}</div>
                                        <small class="text-body-secondary">{{ $order->customer_email }}</small>
                                        @if ($order->customer_identification)
                                            <div class="text-body-secondary small">{{ $order->customer_identification }}</div>
                                        @endif
                                    </td>
                                    <td>{{ $order->created_at?->format('d/m/Y H:i') }}</td>
                                    <td>
                                        <span class="badge {{ $statusClasses[$order->status] ?? 'text-bg-secondary' }}">
                                            {{ $statusOptions[$order->status] ?? $order->status }}
                                        </span>
                                    </td>
                                    <td>{{ $deliveryMethodOptions[$order->delivery_method] ?? $order->delivery_method }}</td>
                                    <td class="text-end fw-semibold">$ {{ App\Support\Money::format($order->total) }}</td>
                                    <td class="text-end">
                                        <a
                                            href="{{ route('admin.orders.show', $order->id) }}"
                                            class="btn btn-sm btn-outline-primary"
                                        >
                                            Ver detalle
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    @if ($orders->hasPages())
        <div class="mt-4">
            {{ $orders->onEachSide(1)->links('pagination::bootstrap-5') }}
        </div>
    @endif
@endsection
