@extends('layouts.public')

@section('title', 'Estado del pago | Almacenes al Costo')
@section('description', 'Estado de tu pago y pedido.')

@section('content')
    <section class="public-section-placeholder py-5" aria-labelledby="payment-callback-title">
        <div class="container">
            <header class="mb-4">
                <p class="section-eyebrow mb-2">Pago</p>
                <h1 class="display-6 fw-bold mb-3" id="payment-callback-title">Estado del pago</h1>
            </header>

            @if ($order === null)
                <div class="section-placeholder-card p-4">
                    <p class="mb-3 text-body-secondary">No podemos mostrar la información de este pedido. Ábrelo desde el navegador o la cuenta con la que compraste, o comunícate con la tienda.</p>
                    <a href="{{ route('catalog.index') }}" class="btn btn-brand">Volver al catálogo</a>
                </div>
            @else
                <x-public.order-status :order="$order" />
                <a href="{{ route('orders.confirmation', ['orderReference' => $order->reference]) }}" class="btn btn-brand">
                    Ver estado del pedido
                </a>
            @endif
        </div>
    </section>
@endsection
