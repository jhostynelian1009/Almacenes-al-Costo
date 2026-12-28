<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\Promotion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creates or edits a coupon. The status has its own action and is ignored here.
 */
class SavePromotionRequest extends FormRequest
{
    public const DATE_FORMAT = 'Y-m-d\TH:i';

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
            'code' => ['bail', 'required', 'string', 'max:50', 'regex:/\A[A-Z0-9_-]+\z/', Rule::unique('promotions', 'code')->ignore($this->route('promotion'))],
            'type' => ['bail', 'required', 'string', Rule::in([Promotion::TYPE_PERCENTAGE, Promotion::TYPE_FIXED])],
            'value' => ['bail', 'required', 'numeric', 'decimal:0,2', 'min:0.01', $this->isPercentage() ? 'max:99.99' : 'max:99999999.99'],
            'starts_at' => ['bail', 'nullable', 'string', 'date_format:'.self::DATE_FORMAT],
            'ends_at' => ['bail', 'nullable', 'string', 'date_format:'.self::DATE_FORMAT, 'after:starts_at'],
            'max_uses' => ['bail', 'nullable', 'integer', 'min:1', 'max:4294967295'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'Ingresa el código del cupón.',
            'code.unique' => 'Ya existe un cupón con ese código.',
            'code.*' => 'El código admite hasta 50 letras sin tilde, números, guiones y guiones bajos.',
            'type.*' => 'Selecciona un tipo de descuento válido.',
            'value.*' => $this->isPercentage()
                ? 'El porcentaje debe estar entre 0.01 y 99.99, con un máximo de dos decimales.'
                : 'El valor debe ser mayor que cero, con un máximo de dos decimales.',
            'starts_at.*' => 'La fecha de inicio no es válida.',
            'ends_at.after' => 'La fecha de fin debe ser posterior a la de inicio.',
            'ends_at.*' => 'La fecha de fin no es válida.',
            'max_uses.*' => 'El máximo de usos debe ser un número entero mayor que cero.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => Promotion::normalizeCode($this->input('code'))]);
        }
    }

    private function isPercentage(): bool
    {
        return $this->input('type') === Promotion::TYPE_PERCENTAGE;
    }
}
