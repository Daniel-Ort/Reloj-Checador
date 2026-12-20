<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ValidateControlPlaneHost
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $host = Str::lower(rtrim($request->getHost(), '.'));
        $centralDomains = array_map(
            static fn ($domain): string => Str::lower(rtrim(trim((string) $domain), '.')),
            (array) config('tenancy.central_domains', []),
        );
        $isCentralDomain = in_array($host, $centralDomains, true);

        if (! $isCentralDomain) {
            $matchingHosts = DB::connection()->table('tenants')
                ->whereRaw('LOWER(primary_domain) = ?', [$host])
                ->limit(2)->count();
            abort_if($matchingHosts === 0, 404);
            abort_if($matchingHosts > 1, 409);
            abort_if($request->is('admin', 'admin/*', 'tenant/choose'), 404);
        }

        return $next($request);
    }
}
