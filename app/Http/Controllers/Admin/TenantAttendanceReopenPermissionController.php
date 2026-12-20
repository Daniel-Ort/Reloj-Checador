<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantAttendanceReopenPermissionController extends Controller
{
    public function store(Request $request, Tenant $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'target_user_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
            'current_password' => ['required', 'current_password'],
            'confirmation' => ['accepted'],
        ]);

        DB::transaction(function () use ($request, $tenant, $validated): void {
            $membership = DB::table('tenant_users')
                ->where('tenant_id', $tenant->id)
                ->where('user_id', $validated['target_user_id'])
                ->lockForUpdate()
                ->first();

            abort_if($membership === null, 404);

            if ($membership->can_reopen_locked_days) {
                return;
            }

            DB::table('tenant_users')->where('id', $membership->id)
                ->update(['can_reopen_locked_days' => true, 'updated_at' => now()]);

            DB::table('tenant_reopen_permission_grants')->insert([
                'tenant_id' => $tenant->id,
                'target_user_id' => $membership->user_id,
                'granted_by' => $request->user()->id,
                'granted_at' => now(),
                'reason' => $validated['reason'],
            ]);
        });

        return back()->with('status', 'Permiso de reapertura concedido.');
    }
}
