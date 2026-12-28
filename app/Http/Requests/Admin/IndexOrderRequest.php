<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexOrderRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    public const STATUSES = [
        Order::STATUS_PENDING_PAYMENT,
        Order::STATUS_VALIDATING,
        Order::STATUS_PAID,
        Order::STATUS_APPROVED,
        Order::STATUS_PREPARING,
        Order::STATUS_SHIPPED,
        Order::STATUS_DELIVERED,
        Order::STATUS_CANCELED,
    ];

    public function authorize(): bool
    {
        return $this->user()?->is_active === true && $this->user()->role === UserRole::Admin;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in(self::STATUSES)],
            'delivery_method' => ['nullable', 'string', Rule::in([
                Order::DELIVERY_STORE_PICKUP,
                Order::DELIVERY_HOME,
            ])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'q.max' => 'La búsqueda no puede superar los 100 caracteres.',
            'status.in' => 'El estado seleccionado no es válido.',
            'delivery_method.in' => 'El método de entrega seleccionado no es válido.',
            'date_from.date_format' => 'La fecha inicial debe tener el formato AAAA-MM-DD.',
            'date_to.date_format' => 'La fecha final debe tener el formato AAAA-MM-DD.',
            'date_to.after_or_equal' => 'La fecha final debe ser igual o posterior a la fecha inicial.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $search = $this->input('q');

        if (is_string($search)) {
            $search = preg_replace('/\s+/u', ' ', trim($search));
            $search = $search === '' ? null : $search;
        }

        $this->merge([
            'q' => $search,
            'status' => $this->input('status') === '' ? null : $this->input('status'),
            'delivery_method' => $this->input('delivery_method') === '' ? null : $this->input('delivery_method'),
            'date_from' => $this->input('date_from') === '' ? null : $this->input('date_from'),
            'date_to' => $this->input('date_to') === '' ? null : $this->input('date_to'),
        ]);
    }
}
