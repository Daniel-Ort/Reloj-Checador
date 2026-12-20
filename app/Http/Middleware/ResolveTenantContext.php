<?php

namespace App\Http\Middleware;

use App\Services\Tenancy\TenantProvisioner;
use App\Services\TenantConnectionManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantContext
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        abort_unless($user, 401);

        $host = Str::lower(rtrim($request->getHost(), '.'));
        $applicationDomain = parse_url((string) config('app.url'), PHP_URL_HOST);
        $centralDomains = (array) config('tenancy.central_domains', [$applicationDomain ?: 'localhost']);
        $centralDomains = array_map(
            static fn ($domain): string => Str::lower(rtrim(trim((string) $domain), '.')),
            $centralDomains,
        );
        $isCentralDomain = in_array($host, $centralDomains, true);
        $central = DB::connection();

        if ($isCentralDomain) {
            $tenantId = $request->session()->get('active_tenant_id');

            if ($tenantId === null) {
                $memberships = $central->table('tenant_users')
                    ->join('tenants', 'tenants.id', '=', 'tenant_users.tenant_id')
                    ->where('tenant_users.user_id', $user->id)
                    ->where('tenants.status', 'active')
                    ->select('tenants.id')
                    ->get();

                abort_unless($memberships->count() === 1, 403);
                $tenantId = $memberships->first()->id;
            }

            $tenant = $central->table('tenants')->where('id', (int) $tenantId)->first();
            abort_unless($tenant, 403);
        } else {
            $tenants = $central->table('tenants')
                ->whereRaw('LOWER(primary_domain) = ?', [$host])
                ->limit(2)->get();
            abort_if($tenants->isEmpty(), 404, 'La empresa solicitada no existe.');
            abort_if($tenants->count() !== 1, 409, 'El dominio está asignado a más de una empresa.');
            $tenant = $tenants->first();
        }

        abort_unless($tenant->status === 'active', 423, 'La empresa no está activa.');

        if (! $isCentralDomain) {
            $sessionTenantId = $request->session()->get('active_tenant_id');
            abort_if($sessionTenantId !== null && (int) $sessionTenantId !== (int) $tenant->id, 403);
        }

        $membership = $central->table('tenant_users')
            ->join('tenants', 'tenants.id', '=', 'tenant_users.tenant_id')
            ->where('tenant_users.tenant_id', $tenant->id)
            ->where('tenant_users.user_id', $user->id)
            ->select('tenants.*', 'tenant_users.role')
            ->first();

        abort_unless($membership, 403);

        if ($roles !== [] && ! in_array($membership->role, $roles, true)) {
            abort(403);
        }

        $database = $central->table('tenant_databases')
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->first();

        abort_unless($database, 409, 'La conexión del tenant no está disponible.');
        abort_if(blank($database->schema_version), 409, 'La base de datos del tenant está pendiente de aprovisionamiento.');
        abort_if(blank($database->operation_id), 409, 'El destino de la empresa no está verificado.');
        abort_unless(
            (string) $database->schema_version === TenantProvisioner::SCHEMA_VERSION,
            426,
            'La base de datos del tenant requiere una actualización de esquema.',
        );

        $connectionManager = app(TenantConnectionManager::class);

        try {
            $connectionManager->activate($database);
        } catch (PDOException $exception) {
            report($exception);
            abort(503, 'La base de datos del tenant no está disponible. Contacta al administrador.');
        }

        try {
            $request->attributes->set('tenant', $membership);

            return $next($request);
        } finally {
            $connectionManager->release();
        }
    }
}
