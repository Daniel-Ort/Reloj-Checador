<?php

namespace App\Providers;

use App\Models\User;
use App\Services\TenantConnectionManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantConnectionManager::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('super-admin', fn (User $user): bool => $user->isSuperAdmin());
        Gate::define('users.manage', fn (User $user, int $tenantId): bool => $user->is_active
            && DB::connection()->table('tenant_users')
                ->join('tenants', 'tenants.id', '=', 'tenant_users.tenant_id')
                ->join('users', 'users.id', '=', 'tenant_users.user_id')
                ->where('tenant_users.user_id', $user->id)
                ->where('tenant_users.tenant_id', $tenantId)
                ->where('tenant_users.role', 'tenant_admin')
                ->where('tenants.status', 'active')
                ->where('users.is_active', true)
                ->exists());

        RateLimiter::for('tenant-kiosk-pin', function (Request $request): Limit {
            $tenantId = data_get($request->attributes->get('tenant'), 'id', 'unknown');
            $employeeCode = Str::lower(trim((string) $request->input('employee_code', '')));
            $ipAddress = $request->ip() ?: 'unknown';

            return Limit::perMinute(5)->by($tenantId.'|'.$ipAddress.'|'.$employeeCode);
        });
    }
}
