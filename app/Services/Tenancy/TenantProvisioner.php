<?php

namespace App\Services\Tenancy;

use App\Models\TenantDatabase;
use App\Services\TenantCredentialResolver;
use Database\Seeders\LaborLawPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

class TenantProvisioner
{
    private const ADMIN_CONNECTION = 'tenant_provision_admin';

    private const TENANT_MIGRATION = 'database/migrations/2026_12_18_000000_create_labor_attendance_schema.php';

    private const TENANT_KIOSK_MIGRATIONS = 'database/migrations/tenant';

    public const SCHEMA_VERSION = '2026_12_20_155848_create_tenant_daily_attendance_caps_table';

    public function provision(TenantDatabase $tenantDatabase): bool
    {
        $this->validateDatabaseName($tenantDatabase->database_name);

        if ($tenantDatabase->getConnection()->transactionLevel() > 0 || DB::connection()->transactionLevel() > 0) {
            throw new LogicException('Tenant databases must be provisioned outside a database transaction.');
        }

        $registryConnection = $tenantDatabase->getConnection();
        $databaseId = $tenantDatabase->getKey();

        if ($databaseId === null) {
            throw new LogicException('Tenant database registry records must be persisted before provisioning.');
        }

        return $registryConnection->transaction(function () use ($registryConnection, $databaseId): bool {
            $tenantDatabase = TenantDatabase::on($registryConnection->getName())
                ->whereKey($databaseId)
                ->lockForUpdate()
                ->first();

            if ($tenantDatabase === null) {
                throw new TenantProvisioningConflictException('Tenant database registry record changed before provisioning.');
            }

            $databaseName = $this->validateDatabaseName($tenantDatabase->database_name);
            $previousSchemaVersion = $tenantDatabase->schema_version;
            $previousOperationId = $tenantDatabase->operation_id;
            $operationId = (string) Str::uuid();

            $databaseCreated = $this->withAdminConnection($tenantDatabase, function ($connection) use ($databaseName, $tenantDatabase): bool {
                if ($this->databaseExistsOn($connection, $databaseName)) {
                    $this->assertDatabaseOwnership($connection, $databaseName, (int) $tenantDatabase->tenant_id);

                    return false;
                }

                try {
                    $connection->statement(sprintf('CREATE DATABASE "%s" WITH ENCODING \'UTF8\' TEMPLATE template0', $databaseName));
                } catch (QueryException $exception) {
                    if (($exception->errorInfo[0] ?? (string) $exception->getCode()) !== '42P04'
                        || ! $this->databaseExistsOn($connection, $databaseName)) {
                        throw $exception;
                    }

                    $this->assertDatabaseOwnership($connection, $databaseName, (int) $tenantDatabase->tenant_id);

                    return false;
                }

                $this->markDatabaseOwnership($connection, $databaseName, (int) $tenantDatabase->tenant_id);

                return true;
            });

            $this->withTenantConnection($tenantDatabase, function (): void {
                foreach ([self::TENANT_MIGRATION, self::TENANT_KIOSK_MIGRATIONS] as $migrationPath) {
                    $migrationExitCode = Artisan::call('migrate', [
                        '--database' => 'tenant',
                        '--path' => $migrationPath,
                        '--force' => true,
                        '--no-interaction' => true,
                    ]);

                    if ($migrationExitCode !== 0) {
                        throw new RuntimeException('Tenant operational migrations failed: '.trim(Artisan::output()));
                    }
                }

                $tenant = DB::connection('tenant');

                if (! $tenant->getSchemaBuilder()->hasTable('labor_law_policies')) {
                    throw new RuntimeException('Tenant migrations did not create labor_law_policies.');
                }

                $seederExitCode = Artisan::call('db:seed', [
                    '--database' => 'tenant',
                    '--class' => LaborLawPolicySeeder::class,
                    '--force' => true,
                    '--no-interaction' => true,
                ]);

                if ($seederExitCode !== 0) {
                    throw new RuntimeException('Tenant labor policy seeding failed: '.trim(Artisan::output()));
                }
            });

            $publication = $registryConnection->table('tenant_databases')->where('id', $databaseId);
            $previousSchemaVersion === null
                ? $publication->whereNull('schema_version')
                : $publication->where('schema_version', $previousSchemaVersion);
            $previousOperationId === null
                ? $publication->whereNull('operation_id')
                : $publication->where('operation_id', $previousOperationId);

            $published = $publication->update([
                'schema_version' => self::SCHEMA_VERSION,
                'operation_id' => $operationId,
                'last_migrated_at' => now(),
                'is_active' => true,
                'updated_at' => now(),
            ]);

            if ($published !== 1) {
                throw new TenantProvisioningConflictException('Tenant schema publication lost its compare-and-swap; retry provisioning.');
            }

            return $databaseCreated;
        });
    }

    public function databaseExists(TenantDatabase $tenantDatabase): bool
    {
        $databaseName = $this->validateDatabaseName($tenantDatabase->database_name);

        return $this->withAdminConnection($tenantDatabase, function ($connection) use ($databaseName, $tenantDatabase): bool {
            if (! $this->databaseExistsOn($connection, $databaseName)) {
                return false;
            }

            $this->assertDatabaseOwnership($connection, $databaseName, (int) $tenantDatabase->tenant_id);

            return true;
        });
    }

    private function validateDatabaseName(string $databaseName): string
    {
        if (preg_match('/^[a-z][a-z0-9_]{2,62}$/', $databaseName) !== 1) {
            throw new InvalidArgumentException('Tenant database names must match ^[a-z][a-z0-9_]{2,62}$.');
        }

        return $databaseName;
    }

    private function databaseExistsOn($connection, string $databaseName): bool
    {
        return $connection->table('pg_database')
            ->where('datname', $databaseName)
            ->exists();
    }

    private function assertDatabaseOwnership($connection, string $databaseName, int $tenantId): void
    {
        $database = $connection->selectOne(
            "SELECT shobj_description(oid, 'pg_database') AS comment FROM pg_database WHERE datname = ?",
            [$databaseName],
        );
        $expectedMarker = sprintf('reloj-checador:tenant:%d', $tenantId);

        if (($database->comment ?? null) !== $expectedMarker) {
            throw new TenantDatabaseOwnershipException(
                "Existing database [{$databaseName}] is not marked as owned by tenant [{$tenantId}]; it was left unchanged.",
            );
        }
    }

    private function markDatabaseOwnership($connection, string $databaseName, int $tenantId): void
    {
        $marker = sprintf('reloj-checador:tenant:%d', $tenantId);
        $quotedMarker = $connection->getPdo()->quote($marker);

        if ($quotedMarker === false) {
            throw new RuntimeException('Could not safely mark the newly created tenant database owner.');
        }

        $connection->statement(sprintf('COMMENT ON DATABASE "%s" IS %s', $databaseName, $quotedMarker));
    }

    private function withAdminConnection(TenantDatabase $tenantDatabase, callable $callback): mixed
    {
        $originalConfig = config('database.connections.'.self::ADMIN_CONNECTION);
        $connectionConfig = config('database.connections.pgsql');
        $connectionConfig['database'] = config('tenancy.admin_database', 'postgres');
        $connectionConfig['host'] = $tenantDatabase->host;
        $connectionConfig['port'] = $tenantDatabase->port;
        $connectionConfig['username'] = $tenantDatabase->username;
        $connectionConfig['password'] = app(TenantCredentialResolver::class)->resolve($tenantDatabase->credential_secret_ref);
        $connectionConfig['sslmode'] = $tenantDatabase->sslmode;
        $connectionConfig['url'] = null;

        config(['database.connections.'.self::ADMIN_CONNECTION => $connectionConfig]);
        DB::purge(self::ADMIN_CONNECTION);

        try {
            $connection = DB::connection(self::ADMIN_CONNECTION);

            if ($connection->transactionLevel() > 0) {
                throw new LogicException('The PostgreSQL administrative connection must not be in a transaction.');
            }

            return $callback($connection);
        } finally {
            DB::purge(self::ADMIN_CONNECTION);
            $this->restoreConnectionConfig(self::ADMIN_CONNECTION, $originalConfig);
        }
    }

    private function withTenantConnection(TenantDatabase $tenantDatabase, callable $callback): mixed
    {
        $originalConfig = config('database.connections.tenant');
        $connectionConfig = config('database.connections.pgsql');
        $connectionConfig['database'] = $tenantDatabase->database_name;
        $connectionConfig['host'] = $tenantDatabase->host;
        $connectionConfig['port'] = $tenantDatabase->port;
        $connectionConfig['username'] = $tenantDatabase->username;
        $connectionConfig['password'] = app(TenantCredentialResolver::class)->resolve($tenantDatabase->credential_secret_ref);
        $connectionConfig['sslmode'] = $tenantDatabase->sslmode;
        $connectionConfig['url'] = null;

        config(['database.connections.tenant' => $connectionConfig]);
        DB::purge('tenant');

        try {
            return $callback();
        } finally {
            DB::purge('tenant');
            $this->restoreConnectionConfig('tenant', $originalConfig);
        }
    }

    private function restoreConnectionConfig(string $name, ?array $originalConfig): void
    {
        if ($originalConfig !== null) {
            config(['database.connections.'.$name => $originalConfig]);

            return;
        }

        $connections = config('database.connections');
        unset($connections[$name]);
        config(['database.connections' => $connections]);
    }
}
