@extends('layouts.public')

@section('title', 'Código de verificación | Almacenes al Costo')
@section('description', 'Ingresa el código para recuperar tu pedido.')

@section('content')
    <section class="public-section-placeholder py-5" aria-labelledby="order-recovery-code-title">
        <div class="container">
            <header class="mb-4">
                <p class="section-eyebrow mb-2">Pedidos</p>
                <h1 class="display-6 fw-bold mb-3" id="order-recovery-code-title">Ingresa tu código</h1>
                <p class="lead text-body-secondary mb-0">
                    Si la referencia corresponde a un pedido hecho sin cuenta, enviamos un código al correo registrado en la compra. Puede tardar unos minutos; revisa también el correo no deseado.
                </p>
            </header>

            <div class="row">
                <div class="col-lg-7">
                    <form class="section-placeholder-card p-4" method="POST" action="{{ route('orders.recovery.verify') }}" novalidate>
                        @csrf

                        <div class="mb-4">
                            <label class="form-label" for="recovery_code">Código de 8 números</label>
                            <input class="form-control @error('recovery_code') is-invalid @enderror" id="recovery_code" name="recovery_code" type="text" inputmode="numeric" maxlength="12" autocomplete="one-time-code" required aria-describedby="recovery-code-help @error('recovery_code') recovery-code-error @enderror" @error('recovery_code') aria-invalid="true" @enderror>
                            <div class="form-text" id="recovery-code-help">Vence a los {{ App\Services\OrderRecoveryService::EXPIRES_IN_MINUTES }} minutos y admite hasta 5 intentos.</div>
                            @error('recovery_code')
                                <div class="invalid-feedback" id="recovery-code-error">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            <button class="btn btn-brand" type="submit">Recuperar pedido</button>
                            <a class="btn btn-outline-brand" href="{{ route('orders.recovery.create') }}">Solicitar otro código</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </section>
@endsection
