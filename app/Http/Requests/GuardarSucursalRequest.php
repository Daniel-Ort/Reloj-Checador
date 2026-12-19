<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarSucursalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $branchId = $this->route('branch');

        return [
            'code' => [
                'required',
                'string',
                'max:64',
                Rule::unique('tenant.branches', 'code')->ignore($branchId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'timezone' => ['nullable', 'string', 'timezone', 'max:64'],
            'address' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'is_active' => $this->boolean('is_active'),
        ]);
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Ingresa el código de la sucursal.',
            'code.max' => 'El código de la sucursal no puede exceder 64 caracteres.',
            'code.unique' => 'Ya existe una sucursal con ese código.',
            'name.required' => 'Ingresa el nombre de la sucursal.',
            'name.max' => 'El nombre de la sucursal no puede exceder 255 caracteres.',
            'timezone.timezone' => 'Selecciona una zona horaria válida.',
            'address.max' => 'La dirección no puede exceder 2000 caracteres.',
        ];
    }
}
