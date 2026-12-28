@extends('layouts.admin')

@section('title', 'Pedido '.$order->reference)

@php
    $breadcrumbs = [
        ['label' => 'Pedidos', 'url' => route('admin.orders.index')],
        ['label' => $order->reference],
    ];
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
    $paymentStatusLabels = [
        'pending' => 'Pendiente',
        'processing' => 'Procesando',
        'completed' => 'Completado',
        'failed' => 'Fallido',
        'expired' => 'Expirado',
        'refunded' => 'Reembolsado',
    ];
    $paymentStatusClasses = [
        'pending' => 'text-bg-warning',
        'processing' => 'text-bg-info',
        'completed' => 'text-bg-success',
        'failed' => 'text-bg-danger',
        'expired' => 'text-bg-secondary',
        'refunded' => 'text-bg-secondary',
    ];
    $paymentMethodLabels = [
        'transfer' => 'Transferencia bancaria',
        'deuna' => 'Deuna',
        'card' => 'Tarjeta',
    ];
    $hasBillingData = $order->customer_identification
        || $order->billing_province
        || $order->billing_city
        || $order->billing_address;
@endphp

@section('content')
    <x-shared.page-header
        :title="'Pedido '.$order->reference"
        subtitle="Detalle completo del pedido, productos, pagos e historial de estados."
    >
        <a class="btn btn-outline-secondary" href="{{ route('admin.orders.index') }}">Volver al listado</a>
    </x-shared.page-header>

    <div class="row g-4">
        <div class="col-12 col-lg-6">
            <section class="card shadow-sm h-100" aria-labelledby="order-general-heading">
                <div class="card-header">
                    <h2 class="h5 mb-0" id="order-general-heading">Información general</h2>
                </div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-sm-5">Número de pedido</dt>
                        <dd class="col-sm-7"><code>{{ $order->reference }}</code></dd>

                        <dt class="col-sm-5">Fecha de creación</dt>
                        <dd class="col-sm-7">{{ $order->created_at?->format('d/m/Y H:i') }}</dd>

                        <dt class="col-sm-5">Estado actual</dt>
                        <dd class="col-sm-7">
                            <span class="badge {{ $statusClasses[$order->status] ?? 'text-bg-secondary' }}">
                                {{ $statusOptions[$order->status] ?? $order->status }}
                            </span>
                        </dd>

                        <dt class="col-sm-5">Total del pedido</dt>
                        <dd class="col-sm-7 fw-bold">$ {{ App\Support\Money::format($order->total) }}</dd>
                    </dl>
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-6">
            <section class="card shadow-sm h-100" aria-labelledby="order-customer-heading">
                <div class="card-header">
                    <h2 class="h5 mb-0" id="order-customer-heading">Información del cliente</h2>
                </div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-sm-5">Nombre</dt>
                        <dd class="col-sm-7">{{ $order->customer_name }}</dd>

                        <dt class="col-sm-5">Correo electrónico</dt>
                        <dd class="col-sm-7">{{ $order->customer_email }}</dd>

                        <dt class="col-sm-5">Teléfono</dt>
                        <dd class="col-sm-7">{{ $order->customer_phone }}</dd>

                        <dt class="col-sm-5">Identificación</dt>
                        <dd class="col-sm-7">{{ $order->customer_identification ?: 'No registrada' }}</dd>
                    </dl>
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-6">
            <section class="card shadow-sm h-100" aria-labelledby="order-delivery-heading">
                <div class="card-header">
                    <h2 class="h5 mb-0" id="order-delivery-heading">Información de entrega</h2>
                </div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-sm-5">Método de entrega</dt>
                        <dd class="col-sm-7">{{ $deliveryMethodOptions[$order->delivery_method] ?? $order->delivery_method }}</dd>

                        @if ($order->isHomeDelivery())
                            <dt class="col-sm-5">Provincia</dt>
                            <dd class="col-sm-7">{{ $order->province ?: 'No registrada' }}</dd>

                            <dt class="col-sm-5">Ciudad</dt>
                            <dd class="col-sm-7">{{ $order->city ?: 'No registrada' }}</dd>

                            <dt class="col-sm-5">Dirección</dt>
                            <dd class="col-sm-7">{{ $order->address ?: 'No registrada' }}</dd>

                            @if ($order->delivery_reference)
                                <dt class="col-sm-5">Referencia de entrega</dt>
                                <dd class="col-sm-7">{{ $order->delivery_reference }}</dd>
                            @endif
                        @else
                            <dt class="col-sm-5">Modalidad</dt>
                            <dd class="col-sm-7">Retiro en tienda física (Almacenes al Costo)</dd>
                        @endif

                        @if ($order->notes)
                            <dt class="col-sm-5">Notas</dt>
                            <dd class="col-sm-7">{{ $order->notes }}</dd>
                        @endif
                    </dl>
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-6">
            <section class="card shadow-sm h-100" aria-labelledby="order-billing-heading">
                <div class="card-header">
                    <h2 class="h5 mb-0" id="order-billing-heading">Información de facturación</h2>
                </div>
                <div class="card-body">
                    @if ($hasBillingData)
                        <dl class="row mb-0">
                            @if ($order->customer_identification)
                                <dt class="col-sm-5">Identificación</dt>
                                <dd class="col-sm-7">{{ $order->customer_identification }}</dd>
                            @endif
                            @if ($order->billing_province)
                                <dt class="col-sm-5">Provincia</dt>
                                <dd class="col-sm-7">{{ $order->billing_province }}</dd>
                            @endif
                            @if ($order->billing_city)
                                <dt class="col-sm-5">Ciudad</dt>
                                <dd class="col-sm-7">{{ $order->billing_city }}</dd>
                            @endif
                            @if ($order->billing_address)
                                <dt class="col-sm-5">Dirección</dt>
                                <dd class="col-sm-7">{{ $order->billing_address }}</dd>
                            @endif
                        </dl>
                    @else
                        <p class="text-body-secondary mb-0">No se registraron datos adicionales de facturación.</p>
                    @endif
                </div>
            </section>
        </div>

        <div class="col-12">
            <section class="card shadow-sm" aria-labelledby="order-items-heading">
                <div class="card-header">
                    <h2 class="h5 mb-0" id="order-items-heading">Productos del pedido</h2>
                </div>
                <div class="card-body p-0">
                    @if ($order->items->isEmpty())
                        <div class="p-4 text-center text-body-secondary" role="status">
                            No hay productos registrados en este pedido.
                        </div>
                    @else
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Producto</th>
                                        <th scope="col">SKU</th>
                                        <th scope="col" class="text-end">Cantidad</th>
                                        <th scope="col" class="text-end">Precio unitario</th>
                                        <th scope="col" class="text-end">Subtotal</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($order->items as $item)
                                        <tr>
                                            <th scope="row">{{ $item->product_name }}</th>
                                            <td><code>{{ $item->product_sku }}</code></td>
                                            <td class="text-end">{{ $item->quantity }}</td>
                                            <td class="text-end">$ {{ App\Support\Money::format($item->unit_price) }}</td>
                                            <td class="text-end fw-semibold">$ {{ App\Support\Money::format($item->subtotal) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-5">
            <section class="card shadow-sm h-100" aria-labelledby="order-totals-heading">
                <div class="card-header">
                    <h2 class="h5 mb-0" id="order-totals-heading">Resumen económico</h2>
                </div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-7">Subtotal</dt>
                        <dd class="col-5 text-end">$ {{ App\Support\Money::format($order->subtotal) }}</dd>

                        @if ($order->coupon_code !== null)
                            <dt class="col-7 text-break">Cupón {{ $order->coupon_code }}</dt>
                            <dd class="col-5 text-end">- $ {{ App\Support\Money::format($order->discount_amount) }}</dd>
                        @endif

                        <dt class="col-7">Costo de envío</dt>
                        <dd class="col-5 text-end">
                            @if ($order->isHomeDelivery() && (float) $order->shipping_cost === 0.0)
                                Por confirmar ($ {{ App\Support\Money::format($order->shipping_cost) }})
                            @else
                                $ {{ App\Support\Money::format($order->shipping_cost) }}
                            @endif
                        </dd>

                        @if ($order->tax_base_zero !== null)
                            <dt class="col-7">Base imponible 0%</dt>
                            <dd class="col-5 text-end">$ {{ App\Support\Money::format($order->tax_base_zero) }}</dd>
                        @endif

                        @if ($order->tax_base_taxable !== null)
                            <dt class="col-7">Base imponible gravada</dt>
                            <dd class="col-5 text-end">$ {{ App\Support\Money::format($order->tax_base_taxable) }}</dd>
                        @endif

                        @if ($order->tax_amount !== null)
                            <dt class="col-7">Impuestos (IVA)</dt>
                            <dd class="col-5 text-end">$ {{ App\Support\Money::format($order->tax_amount) }}</dd>
                        @endif

                        <dt class="col-7 border-top pt-2 mt-2 fw-bold">Total final</dt>
                        <dd class="col-5 border-top pt-2 mt-2 text-end fw-bold">$ {{ App\Support\Money::format($order->total) }}</dd>
                    </dl>
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-7">
            <section class="card shadow-sm h-100" aria-labelledby="order-receipt-heading">
                <div class="card-header d-flex justify-content-between align-items-center gap-2">
                    <h2 class="h5 mb-0" id="order-receipt-heading">Comprobante de pago</h2>
                    @if ($order->receipt)
                        <a
                            href="{{ route('admin.payments.show', $order->id) }}"
                            class="btn btn-sm btn-outline-primary"
                        >
                            Ir a revisión de pago
                        </a>
                    @endif
                </div>
                <div class="card-body">
                    @if ($order->receipt)
                        <dl class="row mb-0">
                            <dt class="col-sm-5">Disponibilidad</dt>
                            <dd class="col-sm-7">
                                <span class="badge text-bg-info">Comprobante adjunto</span>
                            </dd>

                            <dt class="col-sm-5">Método</dt>
                            <dd class="col-sm-7">{{ $paymentMethodLabels[$order->receipt->payment_method] ?? $order->receipt->payment_method }}</dd>

                            @if ($order->receipt->original_filename)
                                <dt class="col-sm-5">Archivo original</dt>
                                <dd class="col-sm-7">{{ $order->receipt->original_filename }}</dd>
                            @endif

                            @if ($order->receipt->transaction_reference)
                                <dt class="col-sm-5">Referencia</dt>
                                <dd class="col-sm-7">{{ $order->receipt->transaction_reference }}</dd>
                            @endif

                            <dt class="col-sm-5">Fecha de carga</dt>
                            <dd class="col-sm-7">{{ $order->receipt->uploaded_at?->format('d/m/Y H:i') }}</dd>

                            @if ($order->receipt->rejection_reason)
                                <dt class="col-sm-5">Motivo de rechazo previo</dt>
                                <dd class="col-sm-7 text-danger">{{ $order->receipt->rejection_reason }}</dd>
                            @endif
                        </dl>
                    @else
                        <p class="text-body-secondary mb-0">No existe comprobante adjunto para este pedido.</p>
                    @endif
                </div>
            </section>
        </div>

        <div class="col-12">
            <section class="card shadow-sm" aria-labelledby="order-payments-heading">
                <div class="card-header">
                    <h2 class="h5 mb-0" id="order-payments-heading">Información de pagos</h2>
                </div>
                <div class="card-body p-0">
                    @if ($order->payments->isEmpty())
                        <div class="p-4 text-center text-body-secondary" role="status">
                            No hay intentos de pago registrados para este pedido.
                        </div>
                    @else
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Método</th>
                                        <th scope="col">Pasarela</th>
                                        <th scope="col">Estado</th>
                                        <th scope="col">Referencia / Transacción</th>
                                        <th scope="col">Fecha de procesamiento</th>
                                        <th scope="col" class="text-end">Monto</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($order->payments as $payment)
                                        <tr>
                                            <td>{{ $paymentMethodLabels[$payment->payment_method] ?? $payment->payment_method }}</td>
                                            <td><code>{{ $payment->gateway }}</code></td>
                                            <td>
                                                <span class="badge {{ $paymentStatusClasses[$payment->status] ?? 'text-bg-secondary' }}">
                                                    {{ $paymentStatusLabels[$payment->status] ?? $payment->status }}
                                                </span>
                                            </td>
                                            <td>
                                                @if ($payment->transaction_id)
                                                    <code>{{ $payment->transaction_id }}</code>
                                                @else
                                                    <span class="text-body-secondary">—</span>
                                                @endif
                                            </td>
                                            <td>{{ ($payment->updated_at ?? $payment->created_at)?->format('d/m/Y H:i') }}</td>
                                            <td class="text-end fw-semibold">
                                                {{ $payment->currency }} {{ App\Support\Money::format($payment->amount) }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </section>
        </div>

        <div class="col-12">
            @if (! empty($allowedNextStatuses))
                <section class="card shadow-sm mb-4" aria-labelledby="order-transition-heading">
                    <div class="card-header">
                        <h2 class="h5 mb-0" id="order-transition-heading">Gestión operativa de estado</h2>
                    </div>
                    <div class="card-body">
                        <form
                            method="POST"
                            action="{{ route('admin.orders.status.update', $order->id) }}"
                            class="row g-3 align-items-end"
                        >
                            @csrf
                            @method('PATCH')

                            <div class="col-12 col-md-4">
                                <label for="order-next-status" class="form-label">Siguiente estado permitido</label>
                                <select
                                    id="order-next-status"
                                    name="status"
                                    class="form-select @error('status') is-invalid @enderror"
                                    required
                                >
                                    @foreach ($allowedNextStatuses as $nextStatus)
                                        <option value="{{ $nextStatus }}" @selected(old('status', $allowedNextStatuses[0]) === $nextStatus)>
                                            {{ $statusOptions[$nextStatus] ?? $nextStatus }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('status')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-12 col-md-5">
                                <label for="order-status-reason" class="form-label">
                                    Motivo u observación <span class="text-body-secondary">(opcional)</span>
                                </label>
                                <input
                                    type="text"
                                    id="order-status-reason"
                                    name="reason"
                                    maxlength="500"
                                    value="{{ is_string(old('reason')) ? old('reason') : '' }}"
                                    class="form-control @error('reason') is-invalid @enderror"
                                    placeholder="Ej. Empacado y listo para despacho"
                                >
                                @error('reason')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-12 col-md-3">
                                <button
                                    type="submit"
                                    class="btn btn-primary w-100"
                                    onclick="return confirm('¿Confirma el cambio de estado operativo del pedido?')"
                                >
                                    Confirmar cambio de estado
                                </button>
                            </div>
                        </form>
                    </div>
                </section>
            @endif

            @if ($canBeCanceled)
                <section class="card shadow-sm border-danger" aria-labelledby="order-cancel-heading">
                    <div class="card-header">
                        <h2 class="h5 mb-0" id="order-cancel-heading">Cancelar pedido</h2>
                    </div>
                    <div class="card-body">
                        <form
                            method="POST"
                            action="{{ route('admin.orders.cancel', $order->id) }}"
                            class="row g-3"
                        >
                            @csrf

                            <div class="col-12">
                                <label for="order-cancel-reason" class="form-label">Motivo de la cancelación</label>
                                <textarea
                                    id="order-cancel-reason"
                                    name="reason"
                                    rows="2"
                                    maxlength="500"
                                    class="form-control @error('reason') is-invalid @enderror"
                                    aria-describedby="order-cancel-help @error('reason') order-cancel-error @enderror"
                                    required
                                >{{ is_string(old('reason')) ? old('reason') : '' }}</textarea>
                                <div class="form-text" id="order-cancel-help">
                                    Obligatorio. Se liberarán las reservas de inventario y la acción no se puede deshacer.
                                </div>
                                @error('reason')
                                    <div class="invalid-feedback" id="order-cancel-error">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="col-12">
                                <button
                                    type="submit"
                                    class="btn btn-danger"
                                    onclick="return confirm('¿Confirma la cancelación definitiva del pedido?')"
                                >
                                    Cancelar pedido
                                </button>
                            </div>
                        </form>
                    </div>
                </section>
            @endif
        </div>

        <div class="col-12">
            <section class="card shadow-sm" aria-labelledby="order-history-heading">
                <div class="card-header">
                    <h2 class="h5 mb-0" id="order-history-heading">Historial de estados</h2>
                </div>
                <div class="card-body p-0">
                    @if ($order->statusHistories->isEmpty())
                        <div class="p-4 text-center text-body-secondary" role="status">
                            No existen registros en el historial de estados para este pedido.
                        </div>
                    @else
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Fecha y hora</th>
                                        <th scope="col">Estado anterior</th>
                                        <th scope="col">Estado nuevo</th>
                                        <th scope="col">Responsable</th>
                                        <th scope="col">Motivo</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($order->statusHistories as $history)
                                        <tr>
                                            <td>{{ $history->created_at?->format('d/m/Y H:i') }}</td>
                                            <td>
                                                @if ($history->from_status !== null)
                                                    <span class="badge {{ $statusClasses[$history->from_status] ?? 'text-bg-secondary' }}">
                                                        {{ $statusOptions[$history->from_status] ?? $history->from_status }}
                                                    </span>
                                                @else
                                                    <span class="text-body-secondary">Inicio</span>
                                                @endif
                                            </td>
                                            <td>
                                                <span class="badge {{ $statusClasses[$history->to_status] ?? 'text-bg-secondary' }}">
                                                    {{ $statusOptions[$history->to_status] ?? $history->to_status }}
                                                </span>
                                            </td>
                                            <td>{{ $history->changedBy?->name ?? 'Sistema' }}</td>
                                            <td>{{ $history->reason ?: '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </section>
        </div>
    </div>
@endsection
