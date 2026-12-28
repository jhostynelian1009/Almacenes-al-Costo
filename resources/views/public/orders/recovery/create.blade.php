@extends('layouts.public')

@section('title', 'Recuperar un pedido | Almacenes al Costo')
@section('description', 'Recupera el acceso a un pedido hecho sin cuenta.')

@section('content')
    <section class="public-section-placeholder py-5" aria-labelledby="order-recovery-title">
        <div class="container">
            <header class="mb-4">
                <p class="section-eyebrow mb-2">Pedidos</p>
                <h1 class="display-6 fw-bold mb-3" id="order-recovery-title">Recuperar un pedido</h1>
                <p class="lead text-body-secondary mb-0">
                    Si compraste sin cuenta y ya no puedes abrir tu pedido, te enviaremos un código al correo que usaste en la compra.
                </p>
            </header>

            <div class="row">
                <div class="col-lg-7">
                    @if ($isAvailable)
                        <form class="section-placeholder-card p-4" method="POST" action="{{ route('orders.recovery.store') }}" novalidate>
                            @csrf

                            <div class="mb-4">
                                <label class="form-label" for="reference">Referencia del pedido</label>
                                <input class="form-control @error('reference') is-invalid @enderror" id="reference" name="reference" type="text" value="{{ is_string(old('reference')) ? old('reference') : '' }}" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" required aria-describedby="reference-help @error('reference') reference-error @enderror" @error('reference') aria-invalid="true" @enderror>
                                <div class="form-text" id="reference-help">Son 26 letras y números. La encuentras en la confirmación de tu compra.</div>
                                @error('reference')
                                    <div class="invalid-feedback" id="reference-error">{{ $message }}</div>
                                @enderror
                            </div>

                            <button class="btn btn-brand" type="submit">Enviar código</button>
                        </form>
                    @else
                        <div class="alert alert-warning mb-0" role="alert">
                            La recuperación de pedidos no está disponible en este momento. Comunícate con la tienda e indica tu referencia.
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </section>
@endsection
