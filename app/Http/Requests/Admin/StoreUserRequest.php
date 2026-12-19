<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $memberships = $this->input('memberships', []);

        if (is_array($memberships)) {
            $memberships = array_filter($memberships, fn ($membership): bool => is_array($membership) && filter_var($membership['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN));
            $memberships = array_map(fn (array $membership): array => ['enabled' => true, 'role' => $membership['role'] ?? null], $memberships);
        }

        $this->merge(['memberships' => $memberships]);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('super-admin') ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
            'is_active' => ['required', 'boolean'],
            'memberships' => ['required', 'array', 'min:1'],
            'memberships.*.enabled' => ['accepted'],
            'memberships.*.role' => ['required', Rule::in(['super_admin', 'tenant_admin', 'manager', 'employee'])],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'El nombre es obligatorio.',
            'email.required' => 'El correo es obligatorio.',
            'email.unique' => 'Este correo ya está registrado.',
            'password.min' => 'La contraseña debe tener al menos 12 caracteres.',
            'password.confirmed' => 'La confirmación de contraseña no coincide.',
            'memberships.required' => 'Asigna el usuario al menos a una empresa.',
            'memberships.*.role.in' => 'Selecciona un rol válido para cada empresa.',
        ];
    }
}
