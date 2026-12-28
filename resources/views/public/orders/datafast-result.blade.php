@extends('layouts.public')

@section('title', 'Resultado del pago | Almacenes al Costo')
@section('description', 'Resultado seguro del pago con tarjeta.')

@section('content')
    <section class="public-section-placeholder py-5" aria-labelledby="datafast-result-title">
        <div class="container">
            <header class="mb-4">
                <p class="section-eyebrow mb-2">Pago</p>
                <h1 class="display-6 fw-bold mb-3" id="datafast-result-title">Resultado del pago</h1>
            </header>

            @if ($order->isPayable())
                <div class="alert alert-warning mb-4">
                    <h2 class="h5 mb-2">Pago en verificacion</h2>
                    <p class="mb-0">
                        {{ $paymentResponse->message ?? 'Estamos verificando el pago con Datafast.' }}
                        Pedido: <strong>{{ $order->reference }}</strong>
                    </p>
                </div>
            @else
                <x-public.order-status :order="$order" />

                @if ($hasUnappliedCapture)
                    <div class="alert alert-warning mb-4" role="alert">
                        Recibimos un pago con tarjeta que no se aplicó a este pedido. No vuelvas a pagar:
                        comunícate con la tienda e indica tu referencia.
                    </div>
                @endif
            @endif

            <a href="{{ route('orders.confirmation', ['orderReference' => $order->reference]) }}" class="btn btn-brand">
                Ver estado del pedido
            </a>
        </div>
    </section>
@endsection
