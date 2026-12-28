@extends('layouts.admin')

@section('title', 'Promociones')
@php($breadcrumbs = [['label' => 'Promociones']])

@section('content')
    <x-shared.page-header title="Promociones" subtitle="Administra los cupones de descuento.">
        <a class="btn btn-primary" href="{{ route('admin.promotions.create') }}">Crear cupón</a>
    </x-shared.page-header>

    <div class="card shadow-sm">
        <div class="card-body p-0">
            @if ($promotions->isEmpty())
                <div class="p-4 text-center" role="status">
                    <h2 class="h5">No hay cupones registrados</h2>
                    <p class="text-body-secondary mb-0">Crea el primer cupón con el botón «Crear cupón».</p>
                </div>
            @else
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Código</th>
                                <th scope="col">Tipo</th>
                                <th scope="col" class="text-end">Valor</th>
                                <th scope="col">Vigencia</th>
                                <th scope="col" class="text-end">Máximo de usos</th>
                                <th scope="col">Estado</th>
                                <th scope="col" class="text-end">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($promotions as $promotion)
                                @php($isPercentage = $promotion->type === App\Models\Promotion::TYPE_PERCENTAGE)
                                <tr>
                                    <th scope="row"><code>{{ $promotion->code }}</code></th>
                                    <td>{{ $isPercentage ? 'Porcentaje' : 'Valor fijo' }}</td>
                                    <td class="text-end">{{ $isPercentage ? $promotion->value.' %' : '$ '.App\Support\Money::format($promotion->value) }}</td>
                                    <td>
                                        @if ($promotion->starts_at === null && $promotion->ends_at === null)
                                            Sin límite de fechas
                                        @endif
                                        @if ($promotion->starts_at !== null)
                                            <div>Desde {{ $promotion->starts_at->format('d/m/Y H:i') }}</div>
                                        @endif
                                        @if ($promotion->ends_at !== null)
                                            <div>Hasta {{ $promotion->ends_at->format('d/m/Y H:i') }}</div>
                                        @endif
                                    </td>
                                    <td class="text-end">{{ $promotion->max_uses ?? 'Sin límite' }}</td>
                                    <td>
                                        <span class="badge {{ $promotion->is_active ? 'text-bg-success' : 'text-bg-secondary' }}">
                                            {{ $promotion->is_active ? 'Activo' : 'Inactivo' }}
                                        </span>
                                    </td>
                                    <td>
                                        <div class="d-flex flex-wrap justify-content-end gap-2">
                                            <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.promotions.edit', $promotion) }}" aria-label="Editar {{ $promotion->code }}">Editar</a>
                                            <form method="POST" action="{{ route('admin.promotions.status', $promotion) }}" onsubmit="return confirm('¿Confirmas que deseas {{ $promotion->is_active ? 'desactivar' : 'activar' }} este cupón?');">
                                                @csrf
                                                @method('PATCH')
                                                <input type="hidden" name="is_active" value="{{ $promotion->is_active ? '0' : '1' }}">
                                                <button class="btn btn-sm {{ $promotion->is_active ? 'btn-outline-warning' : 'btn-outline-success' }}" type="submit" aria-label="{{ $promotion->is_active ? 'Desactivar' : 'Activar' }} {{ $promotion->code }}">
                                                    {{ $promotion->is_active ? 'Desactivar' : 'Activar' }}
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    @if ($promotions->hasPages())
        <div class="mt-4">
            {{ $promotions->onEachSide(1)->links('pagination::bootstrap-5') }}
        </div>
    @endif
@endsection
