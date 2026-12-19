<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegistrarChecadaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'employee_code' => ['required', 'string', 'max:64'],
            'pin' => ['required', 'string', 'regex:/^[0-9]{4,12}$/'],
            'client_event_id' => ['required', 'uuid'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('employee_code'))) {
            $this->merge(['employee_code' => trim($this->input('employee_code'))]);
        }
    }

    public function messages(): array
    {
        return [
            'employee_code.required' => 'Ingresa el número de empleado.',
            'employee_code.string' => 'El número de empleado no es válido.',
            'employee_code.max' => 'El número de empleado no es válido.',
            'pin.required' => 'Ingresa el PIN.',
            'pin.regex' => 'El PIN debe contener entre 4 y 12 dígitos.',
            'client_event_id.required' => 'No se pudo identificar la checada. Inténtalo de nuevo.',
            'client_event_id.uuid' => 'No se pudo identificar la checada. Inténtalo de nuevo.',
        ];
    }
}
