<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResetUserPasswordRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PlanLimitService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class AdminUserController extends Controller
{
    public function index(): View
    {
        return view('admin.users.index', [
            'users' => User::with('memberships.tenant')->orderBy('name')->paginate(15),
        ]);
    }

    public function create(): View
    {
        return view('admin.users.form', [
            'user' => new User(['is_active' => true]),
            'tenants' => Tenant::orderBy('name')->get(),
            'memberships' => [],
        ]);
    }

    public function store(StoreUserRequest $request, PlanLimitService $planLimits): RedirectResponse
    {
        $data = $request->validated();
        $memberships = $data['memberships'];
        unset($data['memberships']);

        $user = DB::transaction(function () use ($data, $memberships, $planLimits): User {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'is_active' => $data['is_active'],
            ]);

            $this->syncMemberships($user, $memberships, $planLimits);

            return $user;
        });

        return redirect()->route('admin.users.edit', $user)->with('status', 'Usuario creado.');
    }

    public function edit(User $user): View
    {
        return view('admin.users.form', [
            'user' => $user->load('memberships.tenant'),
            'tenants' => Tenant::orderBy('name')->get(),
            'memberships' => $user->memberships->keyBy('tenant_id'),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user, PlanLimitService $planLimits): RedirectResponse
    {
        $data = $request->validated();
        $memberships = $data['memberships'];
        unset($data['memberships']);

        DB::transaction(function () use ($user, $data, $memberships, $planLimits): void {
            $user->update($data);
            $this->syncMemberships($user, $memberships, $planLimits);
        });

        return redirect()->route('admin.users.edit', $user)->with('status', 'Usuario actualizado.');
    }

    public function resetPassword(ResetUserPasswordRequest $request, User $user): RedirectResponse
    {
        $user->update(['password' => Hash::make($request->validated('password'))]);

        return redirect()->route('admin.users.edit', $user)->with('status', 'Contraseña restablecida.');
    }

    private function syncMemberships(User $user, array $memberships, PlanLimitService $planLimits): void
    {
        $central = DB::connection();
        $tenantIds = array_map('intval', array_keys($memberships));
        $existingTenantIds = $central->table('tenant_users')->where('user_id', $user->id)->pluck('tenant_id')->map(fn ($id): int => (int) $id)->all();
        $lockTenantIds = array_values(array_unique(array_merge($tenantIds, $existingTenantIds)));
        sort($lockTenantIds);
        $central->table('tenants')->whereIn('id', $lockTenantIds)->orderBy('id')->lockForUpdate()->get();
        $existingTenants = Tenant::whereIn('id', $tenantIds)->get()->keyBy('id');

        if ($existingTenants->count() !== count(array_unique($tenantIds))) {
            abort(422, 'Una o más empresas seleccionadas no existen.');
        }

        foreach ($memberships as $tenantId => $membership) {
            $tenantId = (int) $tenantId;
            $role = $membership['role'];

            if ($role !== 'super_admin') {
                $planLimits->assertCanAddUser($tenantId, in_array($tenantId, $existingTenantIds, true) ? $user->id : null);
            }

            $central->table('tenant_users')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $user->id],
                ['role' => $role, 'updated_at' => now(), 'created_at' => now()],
            );
        }

        $central->table('tenant_users')->where('user_id', $user->id)->whereNotIn('tenant_id', $tenantIds)->delete();
    }
}
