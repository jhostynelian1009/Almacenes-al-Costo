<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyOrderRecoveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('recovery_code'))) {
            $this->merge(['recovery_code' => (string) preg_replace('/[\s-]+/', '', $this->input('recovery_code'))]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'recovery_code' => ['required', 'string', 'regex:/\A[0-9]{8}\z/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'recovery_code.required' => 'Ingresa el código que recibiste por correo.',
            'recovery_code.*' => 'El código tiene 8 números.',
        ];
    }
}
