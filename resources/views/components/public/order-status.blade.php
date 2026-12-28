@props(['order'])

@php($orderStatus = App\Support\PublicOrderStatus::for($order))

<div class="alert alert-{{ $orderStatus->variant }} mb-4">
    <h2 class="h5 mb-2">{{ $orderStatus->label }}</h2>
    <p class="mb-0">
        {{ $orderStatus->message }}
        Pedido: <strong>{{ $order->reference }}</strong>
    </p>
</div>
