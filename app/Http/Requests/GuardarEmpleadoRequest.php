<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class GuardarEmpleadoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $employeeId = $this->route('employee');
        $pinRules = $employeeId === null
            ? ['required', 'string', 'regex:/^[0-9]{4,8}$/']
            : ['nullable', 'string', 'regex:/^[0-9]{4,8}$/'];

        $rules = [
            'branch_id' => ['required', 'integer', Rule::exists('tenant.branches', 'id')],
            'employee_code' => [
                'required',
                'string',
                'max:64',
                Rule::unique('tenant.employees', 'employee_code')->ignore($employeeId),
            ],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'pin' => $pinRules,
            'hired_at' => ['nullable', 'date'],
            'is_active' => ['required', 'boolean'],
        ];

        if (Schema::connection('tenant')->hasTable('shifts')) {
            $rules['default_shift_id'] = ['nullable', 'integer', Rule::exists('tenant.shifts', 'id')];
        }

        if (Schema::connection('tenant')->hasTable('labor_law_policies')) {
            $rules['policy_id'] = ['nullable', 'integer', Rule::exists('tenant.labor_law_policies', 'id')];
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'pin' => $this->input('pin') === '' ? null : $this->input('pin'),
            'is_active' => $this->boolean('is_active'),
        ]);
    }

    public function messages(): array
    {
        return [
            'branch_id.required' => 'Selecciona una sucursal para el empleado.',
            'branch_id.exists' => 'La sucursal seleccionada no pertenece a esta empresa.',
            'employee_code.required' => 'Ingresa el número de empleado.',
            'employee_code.max' => 'El número de empleado no puede exceder 64 caracteres.',
            'employee_code.unique' => 'Ya existe un empleado con ese número.',
            'name.required' => 'Ingresa el nombre completo del empleado.',
            'email.email' => 'Ingresa un correo electrónico válido.',
            'phone.max' => 'El teléfono no puede exceder 32 caracteres.',
            'pin.required' => 'Define un PIN de 4 a 8 dígitos.',
            'pin.regex' => 'El PIN debe contener entre 4 y 8 dígitos.',
            'hired_at.date' => 'Ingresa una fecha de contratación válida.',
            'default_shift_id.exists' => 'El turno seleccionado no es válido.',
            'policy_id.exists' => 'La política seleccionada no es válida.',
        ];
    }
}
