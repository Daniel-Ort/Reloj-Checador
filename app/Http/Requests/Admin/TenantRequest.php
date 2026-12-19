<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (filled($this->input('slug'))) {
            return;
        }

        $routeTenant = $this->route('tenant');

        if (is_object($routeTenant)) {
            $this->merge(['slug' => $routeTenant->slug]);

            return;
        }

        if (filled($this->input('name'))) {
            $this->merge(['slug' => $this->availableSlug(Str::slug((string) $this->input('name')))]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->can('super-admin') ?? false;
    }

    public function rules(): array
    {
        $routeTenant = $this->route('tenant');
        $tenantId = is_object($routeTenant) ? $routeTenant->id : $routeTenant;
        $databaseId = $tenantId
            ? DB::connection()->table('tenant_databases')->where('tenant_id', $tenantId)->value('id')
            : null;

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'alpha_dash', 'max:100', Rule::unique('tenants', 'slug')->ignore($tenantId)],
            'primary_domain' => ['nullable', 'string', 'max:255', Rule::unique('tenants', 'primary_domain')->ignore($tenantId)],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'status' => ['required', Rule::in(['provisioning', 'active', 'suspended', 'cancelled'])],
            'timezone' => ['required', 'timezone'],
            'database' => ['nullable', 'array:database_name,host,port,username,credential_secret_ref,sslmode,is_active'],
            'database.database_name' => ['nullable', 'regex:/^[a-z][a-z0-9_]{2,62}$/', Rule::unique('tenant_databases', 'database_name')->ignore($databaseId)],
            'database.host' => ['nullable', 'string', 'max:255'],
            'database.port' => ['nullable', 'integer', 'between:1,65535'],
            'database.username' => ['nullable', 'string', 'max:255'],
            'database.credential_secret_ref' => ['nullable', 'regex:/^(local-env:DB_PASSWORD|secret:[A-Za-z0-9._-]+)$/'],
            'database.sslmode' => ['nullable', 'in:disable,allow,prefer,require,verify-ca,verify-full'],
            'database.is_active' => ['nullable', 'boolean'],
        ];

        if (! $tenantId) {
            $rules['admin_name'] = ['required', 'string', 'max:255'];
            $rules['admin_email'] = ['required', 'email', 'max:255'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'name.required' => 'El nombre de la empresa es obligatorio.',
            'slug.required' => 'El identificador de la empresa es obligatorio.',
            'slug.unique' => 'Este identificador ya está registrado.',
            'primary_domain.unique' => 'Este dominio ya está asignado.',
            'plan_id.exists' => 'Selecciona un plan válido.',
            'status.in' => 'Selecciona un estado válido.',
            'timezone.timezone' => 'Selecciona una zona horaria válida.',
            'database.database_name.regex' => 'El nombre de la base debe tener entre 3 y 63 caracteres: empezar con minúscula y usar solo minúsculas, números y guion bajo.',
            'database.credential_secret_ref.regex' => 'Indica una referencia segura del secreto, no la contraseña.',
        ];
    }

    private function availableSlug(string $base): string
    {
        $base = substr($base ?: 'empresa', 0, 100);
        $candidate = $base;
        $suffix = 2;

        while (DB::connection()->table('tenants')->where('slug', $candidate)->exists()) {
            $ending = '-'.$suffix++;
            $candidate = substr($base, 0, 100 - strlen($ending)).$ending;
        }

        return $candidate;
    }
}
