@extends('layouts.admin')

@section('title', 'Crear cupón')
@php($breadcrumbs = [
    ['label' => 'Promociones', 'url' => route('admin.promotions.index')],
    ['label' => 'Crear'],
])

@section('content')
    <x-shared.page-header title="Crear cupón" subtitle="El cupón se guarda activo. Puedes desactivarlo desde el listado." />

    <div class="card shadow-sm">
        <div class="card-body">
            <form method="POST" action="{{ route('admin.promotions.store') }}">
                @csrf
                @include('admin.promotions._form', ['promotion' => null])

                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-primary" type="submit">Guardar cupón</button>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.promotions.index') }}">Cancelar</a>
                </div>
            </form>
        </div>
    </div>
@endsection
