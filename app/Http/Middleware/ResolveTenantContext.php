<?php

namespace App\Http\Middleware;

use App\Services\TenantConnectionManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantContext
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $tenantId = $request->session()->get('active_tenant_id');
        $central = DB::connection();

        $memberships = $central->table('tenant_users')
            ->join('tenants', 'tenants.id', '=', 'tenant_users.tenant_id')
            ->where('tenant_users.user_id', $user->id)
            ->where('tenants.status', 'active')
            ->select('tenants.*', 'tenant_users.role')
            ->get();

        $membership = $tenantId
            ? $memberships->firstWhere('id', (int) $tenantId)
            : ($memberships->count() === 1 ? $memberships->first() : null);

        if (! $membership) {
            abort(403);
        }

        if ($roles !== [] && ! in_array($membership->role, $roles, true)) {
            abort(403);
        }

        $database = $central->table('tenant_databases')
            ->where('tenant_id', $membership->id)
            ->where('is_active', true)
            ->first();

        abort_unless($database, 503, 'La conexión del tenant no está disponible.');
        abort_if(
            blank($database->schema_version),
            503,
            'La base de datos del tenant está pendiente de aprovisionamiento. Contacta al administrador.',
        );

        $connectionManager = app(TenantConnectionManager::class);

        try {
            try {
                $connectionManager->activate($database);
            } catch (PDOException $exception) {
                report($exception);
                abort(503, 'La base de datos del tenant no está disponible. Contacta al administrador.');
            }

            $request->attributes->set('tenant', $membership);

            return $next($request);
        } finally {
            $connectionManager->release();
        }
    }
}
