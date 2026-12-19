@extends('layouts.public')

@section('title', 'Pago del pedido | Almacenes al Costo')
@section('description', 'Completa el pago de tu pedido mediante transferencia bancaria, Deuna o tarjeta.')

@section('content')
    <section class="public-section-placeholder py-5" aria-labelledby="payment-title">
        <div class="container">
            <header class="mb-4">
                <p class="section-eyebrow mb-2">Pago</p>
                <h1 class="display-6 fw-bold mb-3" id="payment-title">Completar pago</h1>
                <p class="lead text-body-secondary mb-0">
                    Pedido: <strong>{{ $order->reference }}</strong> — Total: <strong>$ {{ App\Support\Money::format($order->total) }}</strong>
                </p>
            </header>

            @if ($errors->any())
                <div class="alert alert-danger mb-4">
                    <ul class="mb-0">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if (session('error'))
                <div class="alert alert-danger mb-4">{{ session('error') }}</div>
            @endif

            <div class="row g-4">
                {{-- Método: Transferencia Bancaria --}}
                @if (in_array('transfer', $availableMethods ?? $enabledMethods, true))
                    <div class="col-lg-6">
                        <div class="section-placeholder-card p-4 h-100">
                            <h2 class="h5 mb-3">Transferencia bancaria</h2>
                            <p class="text-body-secondary mb-3">
                                Realiza una transferencia a la siguiente cuenta y adjunta el comprobante.
                            </p>

                            <dl class="row mb-4">
                                @if (!empty($bankConfig['name']))
                                    <dt class="col-sm-5">Banco</dt>
                                    <dd class="col-sm-7">{{ $bankConfig['name'] }}</dd>
                                @endif
                                @if (!empty($bankConfig['account_holder']))
                                    <dt class="col-sm-5">Titular</dt>
                                    <dd class="col-sm-7">{{ $bankConfig['account_holder'] }}</dd>
                                @endif
                                @if (!empty($bankConfig['account_number']))
                                    <dt class="col-sm-5">Cuenta</dt>
                                    <dd class="col-sm-7">{{ $bankConfig['account_number'] }}</dd>
                                @endif
                                @if (!empty($bankConfig['account_type']))
                                    <dt class="col-sm-5">Tipo</dt>
                                    <dd class="col-sm-7">{{ $bankConfig['account_type'] }}</dd>
                                @endif
                                @if (!empty($bankConfig['identification']))
                                    <dt class="col-sm-5">RUC/Cédula</dt>
                                    <dd class="col-sm-7">{{ $bankConfig['identification'] }}</dd>
                                @endif
                                <dt class="col-sm-5">Monto exacto</dt>
                                <dd class="col-sm-7 fw-bold">$ {{ App\Support\Money::format($order->total) }}</dd>
                                @if (!empty($bankConfig['reference_instructions']))
                                    <dt class="col-sm-5">Referencia</dt>
                                    <dd class="col-sm-7">{{ $bankConfig['reference_instructions'] }}</dd>
                                @endif
                            </dl>

                            <form
                                id="upload-receipt-form"
                                method="POST"
                                action="{{ route('orders.payment.upload', ['orderReference' => $order->reference]) }}"
                                enctype="multipart/form-data"
                            >
                                @csrf
                                <input type="hidden" name="payment_method" value="transfer">

                                <div class="mb-3">
                                    <label for="receipt" class="form-label">Comprobante de transferencia</label>
                                    <input
                                        type="file"
                                        class="form-control @error('receipt') is-invalid @enderror"
                                        id="receipt"
                                        name="receipt"
                                        accept=".pdf,.jpg,.jpeg,.png,.webp"
                                        required
                                    >
                                    @error('receipt')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                    <div class="form-text">PDF, JPEG, PNG o WebP. Máximo 4 MB.</div>
                                </div>

                                <div class="mb-3">
                                    <label for="transaction_reference" class="form-label">
                                        Número de comprobante <span class="text-body-secondary">(opcional)</span>
                                    </label>
                                    <input
                                        type="text"
                                        class="form-control"
                                        id="transaction_reference"
                                        name="transaction_reference"
                                        maxlength="100"
                                        value="{{ old('transaction_reference') }}"
                                    >
                                </div>

                                <button type="submit" class="btn btn-brand w-100" id="submit-receipt-btn">
                                    Enviar comprobante
                                </button>
                            </form>
                        </div>
                    </div>
                @endif

                {{-- Método: Deuna QR manual --}}
                <div class="col-lg-6">
                    <div class="section-placeholder-card p-4 h-100 {{ $deunaAvailable ? '' : 'opacity-75' }}" @if (! $deunaAvailable) aria-disabled="true" @endif>
                        <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                            <h2 class="h5 mb-0">Pago con Deuna</h2>
                            @if (! $deunaAvailable)
                                <span class="badge text-bg-secondary">Próximamente disponible</span>
                            @endif
                        </div>

                        @if ($deunaAvailable)
                            <p class="text-body-secondary mb-3">
                                Escanea el código QR con la aplicación Deuna para realizar tu pago.
                            </p>
                            <div class="text-center mb-4">
                                <img src="{{ $deunaQrUrl ?? config('payment.deuna.qr_image_url') }}" alt="Código QR Deuna" class="img-fluid" style="max-width: 200px;">
                            </div>
                            <p class="small text-body-secondary">
                                Una vez realizado el pago, adjunta el comprobante generado por Deuna.
                            </p>
                            <form
                                method="POST"
                                action="{{ route('orders.payment.upload', ['orderReference' => $order->reference]) }}"
                                enctype="multipart/form-data"
                            >
                                @csrf
                                <input type="hidden" name="payment_method" value="deuna">

                                <div class="mb-3">
                                    <label for="receipt-deuna" class="form-label">Comprobante Deuna</label>
                                    <input
                                        type="file"
                                        class="form-control @error('receipt') is-invalid @enderror"
                                        id="receipt-deuna"
                                        name="receipt"
                                        accept=".pdf,.jpg,.jpeg,.png,.webp"
                                        required
                                    >
                                    @error('receipt')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                    <div class="form-text">PDF, JPEG, PNG o WebP. Máximo 4 MB.</div>
                                </div>

                                <div class="mb-3">
                                    <label for="transaction_reference_deuna" class="form-label">
                                        Número de comprobante <span class="text-body-secondary">(opcional)</span>
                                    </label>
                                    <input
                                        type="text"
                                        class="form-control"
                                        id="transaction_reference_deuna"
                                        name="transaction_reference"
                                        maxlength="100"
                                        value="{{ old('transaction_reference') }}"
                                    >
                                </div>

                                <button type="submit" class="btn btn-outline-brand w-100">
                                    Enviar comprobante Deuna
                                </button>
                            </form>
                        @else
                            <p class="text-body-secondary mb-0">
                                Estamos preparando esta forma de pago.
                            </p>
                        @endif
                    </div>
                </div>

                {{-- Método futuro: Datafast Dataweb --}}
                <div class="col-lg-6">
                    <div class="section-placeholder-card p-4 h-100 opacity-75" aria-disabled="true">
                        <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                            <h2 class="h5 mb-0">Pago con tarjeta</h2>
                            <span class="badge text-bg-secondary">Próximamente disponible</span>
                        </div>
                        <p class="text-body-secondary mb-0">
                            Estamos preparando el pago seguro en línea con tarjeta.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection
