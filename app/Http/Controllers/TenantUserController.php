<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\PlanLimitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TenantUserController extends Controller
{
    public function index(Request $request): View
    {
        $tenantId = (int) $request->attributes->get('tenant')->id;
        Gate::authorize('users.manage', $tenantId);

        $users = DB::connection()->table('tenant_users')
            ->join('users', 'users.id', '=', 'tenant_users.user_id')
            ->where('tenant_users.tenant_id', $tenantId)
            ->where('tenant_users.role', '!=', 'super_admin')
            ->orderBy('users.name')->orderBy('users.id')
            ->select('users.id', 'users.name', 'users.email', 'users.is_active', 'tenant_users.role')
            ->paginate(15);

        return view('tenant.users.index', compact('users'));
    }

    public function store(Request $request, PlanLimitService $planLimits): RedirectResponse
    {
        $tenantId = (int) $request->attributes->get('tenant')->id;
        Gate::authorize('users.manage', $tenantId);
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
            'role' => ['required', Rule::in(['tenant_admin', 'manager', 'employee'])],
        ]);

        DB::connection()->transaction(function () use ($request, $tenantId, $data, $planLimits): void {
            $planLimits->assertCanAddUser($tenantId);
            Gate::forUser($request->user())->authorize('users.manage', $tenantId);

            if (DB::connection()->table('users')->whereRaw('LOWER(email) = ?', [$data['email']])->exists()) {
                throw ValidationException::withMessages(['email' => 'Este correo ya está registrado.']);
            }

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'is_active' => true,
            ]);
            $user->memberships()->create(['tenant_id' => $tenantId, 'role' => $data['role']]);
        });

        return redirect()->route('tenant.users.index')->with('status', 'Usuario creado.');
    }

    public function update(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::in(['tenant_admin', 'manager', 'employee'])],
        ]);
        $this->changeMembership($request, $user, $data['role']);

        return redirect()->route('tenant.users.index')->with('status', 'Rol actualizado.');
    }

    public function destroy(Request $request, int $user): RedirectResponse
    {
        $this->changeMembership($request, $user, null);

        return redirect()->route('tenant.users.index')->with('status', 'Acceso a la empresa retirado.');
    }

    private function changeMembership(Request $request, int $userId, ?string $role): void
    {
        $tenantId = (int) $request->attributes->get('tenant')->id;
        Gate::authorize('users.manage', $tenantId);

        DB::connection()->transaction(function () use ($request, $tenantId, $userId, $role): void {
            $central = DB::connection();
            $central->table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            Gate::forUser($request->user())->authorize('users.manage', $tenantId);
            $membership = $central->table('tenant_users')
                ->join('users', 'users.id', '=', 'tenant_users.user_id')
                ->where('tenant_users.tenant_id', $tenantId)
                ->where('tenant_users.user_id', $userId)
                ->where('tenant_users.role', '!=', 'super_admin')
                ->select('tenant_users.id', 'tenant_users.role', 'users.is_active')
                ->first();
            abort_unless($membership, 404);

            if ($membership->role === 'tenant_admin' && $membership->is_active && $role !== 'tenant_admin') {
                $activeAdministrators = $central->table('tenant_users')
                    ->join('users', 'users.id', '=', 'tenant_users.user_id')
                    ->where('tenant_users.tenant_id', $tenantId)
                    ->where('tenant_users.role', 'tenant_admin')
                    ->where('users.is_active', true)
                    ->count();
                abort_if($activeAdministrators <= 1, 409, 'No se puede retirar al último administrador activo.');
            }

            $query = $central->table('tenant_users')->where('id', $membership->id);
            if ($role === null) {
                $query->delete();
            } else {
                $query->update(['role' => $role, 'updated_at' => now()]);
            }
        });
    }
}
