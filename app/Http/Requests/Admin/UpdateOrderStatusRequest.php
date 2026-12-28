<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrderStatusRequest extends FormRequest
{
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
            'status' => ['required', 'string', Rule::in([
                Order::STATUS_PREPARING,
                Order::STATUS_SHIPPED,
                Order::STATUS_DELIVERED,
            ])],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.required' => 'Debe seleccionar el nuevo estado operativo.',
            'status.in' => 'El estado operativo seleccionado no está permitido.',
            'reason.max' => 'El motivo no puede superar los 500 caracteres.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');

        if (is_string($reason)) {
            $reason = trim($reason);
            $reason = $reason === '' ? null : $reason;
        }

        $this->merge([
            'reason' => $reason,
        ]);
    }
}
