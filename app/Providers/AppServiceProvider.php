<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('super-admin', fn (User $user): bool => $user->isSuperAdmin());

        RateLimiter::for('tenant-kiosk-pin', function (Request $request): Limit {
            $tenantId = data_get($request->attributes->get('tenant'), 'id', 'unknown');
            $employeeCode = Str::lower(trim((string) $request->input('employee_code', '')));
            $ipAddress = $request->ip() ?: 'unknown';

            return Limit::perMinute(5)->by($tenantId.'|'.$ipAddress.'|'.$employeeCode);
        });
    }
}
