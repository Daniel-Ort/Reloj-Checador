<?php

namespace App\Services;

use RuntimeException;

class TenantCredentialResolver
{
    public function resolve(string $reference): string
    {
        if (preg_match('/^local-env:([A-Z][A-Z0-9_]*)$/', $reference, $matches) === 1) {
            if (! app()->environment(['local', 'testing'])) {
                throw new RuntimeException('Local environment secret references are disabled outside local/testing.');
            }

            $key = $matches[1];

            if ($key !== 'DB_PASSWORD') {
                throw new RuntimeException('Unsupported local tenant credential reference.');
            }

            return (string) config('database.connections.pgsql.password');
        }

        if (preg_match('/^secret:([A-Za-z0-9._-]+)$/', $reference, $matches) === 1) {
            $secret = config('tenant_databases.credentials.'.$matches[1]);

            if (is_string($secret) && $secret !== '') {
                return $secret;
            }
        }

        throw new RuntimeException('Tenant database credential reference is not resolvable.');
    }
}
