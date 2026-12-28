@extends('layouts.admin')

@section('title', 'Clientes')
@php($breadcrumbs = [['label' => 'Clientes']])

@section('content')
    <x-shared.page-header
        title="Clientes"
        subtitle="Consulta los datos de contacto de quienes han comprado en la tienda, según su pedido más reciente."
    />

    <div class="card shadow-sm">
        <div class="card-body p-0">
            @if ($customers->isEmpty())
                <div class="p-4 text-center" role="status">
                    <h2 class="h5">Todavía no hay clientes</h2>
                    <p class="text-body-secondary mb-0">
                        Cuando alguien complete un checkout, sus datos de contacto aparecerán aquí.
                    </p>
                </div>
            @else
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Nombre</th>
                                <th scope="col">Correo electrónico</th>
                                <th scope="col">Teléfono</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($customers as $customer)
                                <tr>
                                    <th scope="row">{{ $customer->customer_name }}</th>
                                    <td>{{ $customer->customer_email }}</td>
                                    <td>{{ $customer->customer_phone }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    @if ($customers->hasPages())
        <div class="mt-4">
            {{ $customers->onEachSide(1)->links('pagination::bootstrap-5') }}
        </div>
    @endif
@endsection
