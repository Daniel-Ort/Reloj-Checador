<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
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
        $userId = $this->route('user')?->id ?? $this->route('user');

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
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
            'memberships.required' => 'Asigna el usuario al menos a una empresa.',
            'memberships.*.role.in' => 'Selecciona un rol válido para cada empresa.',
        ];
    }
}
