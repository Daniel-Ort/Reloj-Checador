<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TenantAccessController extends Controller
{
    public function choose(Request $request): View
    {
        $tenants = DB::connection()->table('tenant_users')
            ->join('tenants', 'tenants.id', '=', 'tenant_users.tenant_id')
            ->where('tenant_users.user_id', $request->user()->id)
            ->where('tenants.status', 'active')
            ->select('tenants.id', 'tenants.name', 'tenant_users.role')
            ->orderBy('tenants.name')
            ->get();

        abort_if($tenants->isEmpty(), 403);

        return view('tenant.choose', compact('tenants'));
    }

    public function select(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['required', 'integer'],
        ], [
            'tenant_id.required' => 'Selecciona una empresa.',
        ]);

        $membership = DB::connection()->table('tenant_users')
            ->join('tenants', 'tenants.id', '=', 'tenant_users.tenant_id')
            ->where('tenant_users.user_id', $request->user()->id)
            ->where('tenant_users.tenant_id', $validated['tenant_id'])
            ->where('tenants.status', 'active')
            ->select('tenant_users.role')
            ->first();

        abort_unless($membership, 403);
        $request->session()->put('active_tenant_id', (int) $validated['tenant_id']);

        return redirect()->route($membership->role === 'employee' ? 'employee.clock' : 'tenant.dashboard');
    }
}
