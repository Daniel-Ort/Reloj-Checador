<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class LoginDestination
{
    public function routeFor(User $user): ?string
    {
        if (! $user->is_active) {
            return null;
        }

        if ($user->isSuperAdmin()) {
            return 'admin.dashboard';
        }

        $memberships = DB::connection()
            ->table('tenant_users')
            ->join('tenants', 'tenants.id', '=', 'tenant_users.tenant_id')
            ->where('tenant_users.user_id', $user->id)
            ->where('tenants.status', 'active')
            ->select('tenant_users.role')
            ->get();

        if ($memberships->isEmpty()) {
            return null;
        }

        if ($memberships->count() > 1) {
            return 'tenant.choose';
        }

        return match ($memberships->first()->role) {
            'tenant_admin', 'manager' => 'tenant.dashboard',
            'employee' => 'employee.clock',
            default => null,
        };
    }
}
