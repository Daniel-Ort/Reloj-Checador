<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminDashboardController extends Controller
{
    public function __invoke(): View
    {
        $central = DB::connection();

        return view('admin.dashboard', [
            'tenantCount' => $central->table('tenants')->count(),
            'activeTenantCount' => $central->table('tenants')->where('status', 'active')->count(),
            'userCount' => $central->table('users')->count(),
            'databaseCount' => $central->table('tenant_databases')->where('is_active', true)->count(),
            'recentTenants' => $central->table('tenants')->latest('created_at')->limit(6)->get(),
        ]);
    }
}
