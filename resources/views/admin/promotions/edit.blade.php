@extends('layouts.admin')

@section('title', 'Editar cupón')
@php($breadcrumbs = [
    ['label' => 'Promociones', 'url' => route('admin.promotions.index')],
    ['label' => $promotion->code],
])

@section('content')
    <x-shared.page-header :title="'Editar '.$promotion->code" subtitle="Los pedidos que ya usaron el cupón conservan su código y su descuento." />

    <div class="card shadow-sm">
        <div class="card-body">
            <form method="POST" action="{{ route('admin.promotions.update', $promotion) }}">
                @csrf
                @method('PUT')
                @include('admin.promotions._form')

                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-primary" type="submit">Guardar cambios</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.promotions.index') }}">Cancelar</a>
                </div>
            </form>
        </div>
    </div>
@endsection
