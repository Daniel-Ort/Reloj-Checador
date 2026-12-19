<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanLimitService
{
    public function assertCanAddUser(int $tenantId, ?int $existingUserId = null): void
    {
        $connection = DB::connection();
        $tenant = $connection->table('tenants')->where('id', $tenantId)->lockForUpdate()->first();

        if (! $tenant || in_array($tenant->status, ['suspended', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'memberships' => 'No se pueden agregar usuarios a una empresa suspendida o cancelada.',
            ]);
        }

        $plan = $tenant->plan_id
            ? $connection->table('plans')->where('id', $tenant->plan_id)->first()
            : null;

        if (! $plan || ! $plan->is_active) {
            throw ValidationException::withMessages([
                'memberships' => 'Asigna un plan activo antes de agregar usuarios a la empresa.',
            ]);
        }

        $limits = json_decode((string) $plan->limits, true);
        $maxUsers = is_array($limits) ? ($limits['max_users'] ?? null) : null;

        if (! is_numeric($maxUsers)) {
            return;
        }

        $existingMembership = $existingUserId !== null
            && $connection->table('tenant_users')->where('tenant_id', $tenantId)->where('user_id', $existingUserId)->exists();

        if ($existingMembership) {
            return;
        }

        $userCount = $connection->table('tenant_users')
            ->where('tenant_id', $tenantId)
            ->where('role', '!=', 'super_admin')
            ->count();

        if ($userCount >= (int) $maxUsers) {
            throw ValidationException::withMessages([
                'memberships' => 'El plan de esta empresa alcanzó el límite de usuarios.',
            ]);
        }
    }

    public function assertModuleCanBeEnabled(int $tenantId, string $module): void
    {
        $connection = DB::connection();
        $tenant = $connection->table('tenants')->where('id', $tenantId)->first();
        $plan = $tenant?->plan_id
            ? $connection->table('plans')->where('id', $tenant->plan_id)->first()
            : null;

        if (! $tenant || $tenant->status !== 'active' || ! $plan || ! $plan->is_active) {
            throw ValidationException::withMessages([
                'plan' => 'La empresa requiere un plan activo para habilitar módulos.',
            ]);
        }

        $limits = json_decode((string) $plan->limits, true);
        $modules = is_array($limits) ? ($limits['modules'] ?? null) : null;

        if (is_array($modules) && ! in_array($module, $modules, true)) {
            throw ValidationException::withMessages([
                'plan' => 'El plan de la empresa no incluye este módulo.',
            ]);
        }
    }

    public function assertCanAddTenantResource(int $tenantId, string $resource, int $currentCount): void
    {
        $limitKey = match ($resource) {
            'branches' => 'max_branches',
            'employees' => 'max_employees',
            default => throw new \InvalidArgumentException('Unsupported tenant resource limit.'),
        };
        $label = $resource === 'branches' ? 'sucursales' : 'empleados';
        $connection = DB::connection();
        $tenant = $connection->table('tenants')->where('id', $tenantId)->lockForUpdate()->first();

        if (! $tenant || in_array($tenant->status, ['suspended', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                $resource => 'No se pueden agregar registros a una empresa suspendida o cancelada.',
            ]);
        }

        if (! $tenant->plan_id) {
            return;
        }

        $plan = $connection->table('plans')->where('id', $tenant->plan_id)->first();

        if (! $plan || ! $plan->is_active) {
            throw ValidationException::withMessages([
                $resource => 'La empresa requiere un plan activo para administrar '.$label.'.',
            ]);
        }

        $limits = json_decode((string) $plan->limits, true);
        $maximum = is_array($limits) ? ($limits[$limitKey] ?? null) : null;

        if (is_numeric($maximum) && $currentCount >= (int) $maximum) {
            throw ValidationException::withMessages([
                $resource => 'El plan de esta empresa alcanzó el límite de '.$label.'.',
            ]);
        }
    }
}
