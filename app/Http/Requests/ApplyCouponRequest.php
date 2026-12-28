<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ApplyCouponRequest extends FormRequest
{
    protected $redirectRoute = 'checkout.create';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'coupon_code' => ['bail', 'required', 'string', 'max:50'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'coupon_code.required' => 'Ingresa el código del cupón.',
            'coupon_code.*' => 'El cupón no es válido.',
        ];
    }
}
