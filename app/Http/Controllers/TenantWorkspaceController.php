<?php

namespace App\Http\Controllers;

use App\Services\TenantTimezone;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TenantWorkspaceController extends Controller
{
    public function dashboard(Request $request): View
    {
        return view('tenant.dashboard', ['tenant' => $request->attributes->get('tenant')]);
    }

    public function clock(Request $request): View
    {
        return view('tenant.clock', ['tenant' => $request->attributes->get('tenant')]);
    }

    public function kiosk(Request $request, TenantTimezone $tenantTimezone): View
    {
        $tenant = $request->attributes->get('tenant');

        return view('tenant.kiosk', [
            'tenant' => $tenant,
            'timezone' => $tenantTimezone->resolve($tenant->timezone ?? null),
            'serverTime' => now('UTC')->valueOf(),
        ]);
    }
}
