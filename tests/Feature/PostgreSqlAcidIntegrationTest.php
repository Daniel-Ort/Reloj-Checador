<?php

namespace Tests\Feature;

use App\Models\TenantDatabase;
use App\Services\Tenancy\TenantPolicyConfigurationException;
use App\Services\Tenancy\TenantProvisioner;
use App\Services\TenantConnectionManager;
use Database\Seeders\LaborLawPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Tests\TestCase;
use Throwable;

class PostgreSqlAcidIntegrationTest extends TestCase
{
    private ?PDO $adminConnection = null;

    private array $createdDatabases = [];

    private array $postgresConnectionConfig = [];

    private string $centralConnection = 'pgsql_qa_central';

    private string $tenantConnection = 'pgsql_qa_tenant';

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('RUN_POSTGRES_INTEGRATION_TESTS') !== '1') {
            $this->markTestSkipped('Set RUN_POSTGRES_INTEGRATION_TESTS=1 to create disposable PostgreSQL databases.');
        }

        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('The pdo_pgsql PHP extension is unavailable.');
        }

        $this->postgresConnectionConfig = config('database.connections.pgsql');

        try {
            $adminConfig = $this->postgresConnectionConfig;
            $adminConfig['database'] = 'postgres';
            $adminConfig['url'] = null;
            $this->adminConnection = $this->connect($adminConfig);

            $suffix = bin2hex(random_bytes(5));
            $centralDatabase = "relojchecador_qa_central_{$suffix}_test";
            $tenantDatabase = "relojchecador_qa_tenant_{$suffix}_test";

            $this->createDatabase($centralDatabase);
            $this->createDatabase($tenantDatabase);
            $this->configureConnection($this->centralConnection, $centralDatabase);
            $this->configureConnection($this->tenantConnection, $tenantDatabase);
        } catch (PDOException $exception) {
            $this->dropCreatedDatabases();
            $this->markTestSkipped('PostgreSQL is unavailable or cannot create disposable databases (SQLSTATE '.(string) $exception->getCode().').');
        }
    }

    protected function tearDown(): void
    {
        DB::purge($this->centralConnection);
        DB::purge($this->tenantConnection);
        $this->dropCreatedDatabases();

        parent::tearDown();
    }

    public function test_tenant_provisioning_is_idempotent_and_migrates_only_operational_schema(): void
    {
        $this->runArtisan('migrate', [
            '--database' => $this->centralConnection,
            '--path' => 'database/migrations/0001_01_01_000000_create_users_table.php',
            '--force' => true,
        ]);
        $this->runArtisan('migrate', [
            '--database' => $this->centralConnection,
            '--path' => 'database/migrations/central',
            '--force' => true,
        ]);

        $databaseName = 'relojchecador_qa_provisioning_'.bin2hex(random_bytes(5)).'_test';
        $this->createDatabase($databaseName);
        $this->configureConnection('tenant_provisioning_assertion', $databaseName);
        $this->assertFalse(DB::connection('tenant_provisioning_assertion')->getSchemaBuilder()->hasTable('punches'));
        DB::purge('tenant_provisioning_assertion');

        $now = now();
        $tenantId = (int) DB::connection($this->centralConnection)->table('tenants')->insertGetId([
            'name' => 'Provisioning QA',
            'slug' => 'provisioning-qa-'.bin2hex(random_bytes(4)),
            'status' => 'provisioning',
            'timezone' => 'America/Mexico_City',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $tenantDatabase = TenantDatabase::on($this->centralConnection)->create([
            'tenant_id' => $tenantId,
            'database_name' => $databaseName,
            'host' => $this->postgresConnectionConfig['host'],
            'port' => $this->postgresConnectionConfig['port'],
            'username' => $this->postgresConnectionConfig['username'],
            'credential_secret_ref' => 'local-env:DB_PASSWORD',
            'sslmode' => $this->postgresConnectionConfig['sslmode'] ?? 'prefer',
            'is_active' => true,
        ]);

        $provisioner = app(TenantProvisioner::class);

        config([
            'tenancy.labor_policies.2026' => null,
            'tenancy.labor_policies.2027' => null,
        ]);

        $this->assertFalse($provisioner->provision($tenantDatabase));
        $this->assertNotNull($tenantDatabase->fresh()->schema_version);
        $this->configureConnection('tenant_provisioning_assertion', $databaseName);
        $tenantWithoutPolicy = DB::connection('tenant_provisioning_assertion');
        $tenantSchema = $tenantWithoutPolicy->getSchemaBuilder();
        $this->assertTrue($tenantSchema->hasTable('punches'));
        $this->assertTrue($tenantSchema->hasTable('employees'));
        $this->assertTrue($tenantSchema->hasTable('branches'));
        $this->assertTrue($tenantSchema->hasColumn('employees', 'pin_hash'));
        $this->assertTrue($tenantSchema->hasColumn('employees', 'branch_id'));
        $this->assertTrue($tenantSchema->hasColumn('punches', 'client_event_id'));
        $this->assertTrue($tenantSchema->hasColumn('punches', 'recorded_by_user_id'));
        $this->assertTrue($tenantSchema->hasColumn('punches', 'source_channel'));
        $this->assertTrue($tenantSchema->hasColumn('punches', 'branch_id'));
        $this->assertTrue($tenantSchema->hasForeignKey('employees', ['branch_id']));
        $this->assertTrue($tenantSchema->hasForeignKey('punches', ['employee_id']));
        $this->assertTrue($tenantSchema->hasForeignKey('punches', ['branch_id']));
        $this->assertSame(0, $tenantWithoutPolicy->table('labor_law_policies')->count());
        DB::purge('tenant_provisioning_assertion');

        $policyValues = [
            'max_weekly_hours' => 40,
            'max_daily_diurnal_hours' => 8,
            'max_daily_nocturnal_hours' => 7,
            'max_daily_mixed_hours' => 7,
            'mandatory_rest_days_per_week' => 1,
            'max_overtime_hours_per_day' => 2,
            'max_overtime_days_per_week' => 2,
            'max_overtime_double_hours_per_week' => 4,
        ];
        config([
            'tenancy.labor_policies.2026' => json_encode($policyValues),
            'tenancy.labor_policies.2027' => null,
        ]);

        try {
            $provisioner->provision($tenantDatabase->fresh());
            $this->fail('Provisioning should reject a partial labor-policy configuration.');
        } catch (TenantPolicyConfigurationException $exception) {
            $this->assertStringContainsString('LFT_MX_2027_POLICY_JSON', $exception->getMessage());
        }

        $this->assertNull($tenantDatabase->fresh()->schema_version);
        $this->configureConnection('tenant_provisioning_assertion', $databaseName);
        $tenantAfterPartialFailure = DB::connection('tenant_provisioning_assertion');
        $this->assertSame(0, $tenantAfterPartialFailure->table('labor_law_policies')->count());
        DB::purge('tenant_provisioning_assertion');

        config([
            'tenancy.labor_policies.2026' => json_encode($policyValues),
            'tenancy.labor_policies.2027' => json_encode($policyValues),
        ]);

        $this->assertFalse($provisioner->provision($tenantDatabase->fresh()));
        $this->assertFalse($provisioner->provision($tenantDatabase->fresh()));

        $databaseExists = $this->adminConnection()->prepare('SELECT COUNT(*) FROM pg_database WHERE datname = ?');
        $databaseExists->execute([$databaseName]);
        $this->assertSame(1, (int) $databaseExists->fetchColumn());
        $this->assertNotNull($tenantDatabase->fresh()->schema_version);
        $this->assertNotNull($tenantDatabase->fresh()->last_migrated_at);
        $this->assertTrue($tenantDatabase->fresh()->is_active);
        $this->assertArrayNotHasKey('tenant', config('database.connections'));

        $this->configureConnection('tenant_provisioning_assertion', $databaseName);
        $tenant = DB::connection('tenant_provisioning_assertion');
        $this->assertTrue($tenant->getSchemaBuilder()->hasTable('punches'));
        $this->assertTrue($tenant->getSchemaBuilder()->hasTable('labor_law_policies'));
        $this->assertSame(2, $tenant->table('labor_law_policies')->count());
        $this->assertSame('2026_12_19_063953_add_tenant_workforce_schema', $tenantDatabase->fresh()->schema_version);
        $this->assertTrue($tenant->getSchemaBuilder()->hasTable('employees'));
        $this->assertTrue($tenant->getSchemaBuilder()->hasColumn('punches', 'client_event_id'));
        $this->assertFalse($tenant->getSchemaBuilder()->hasTable('tenant_users'));
        $trigger = $tenant->selectOne("SELECT COUNT(*) AS aggregate FROM pg_trigger WHERE tgname = 'punches_immutable' AND NOT tgisinternal");
        $this->assertSame(1, (int) $trigger->aggregate);
        DB::purge('tenant_provisioning_assertion');

        $central = DB::connection($this->centralConnection);
        $this->assertFalse($central->getSchemaBuilder()->hasTable('punches'));
        $this->assertTrue($central->getSchemaBuilder()->hasTable('tenant_users'));
    }

    public function test_postgresql_migrations_constraints_triggers_and_isolation(): void
    {
        $this->runArtisan('migrate', [
            '--database' => $this->centralConnection,
            '--path' => 'database/migrations/0001_01_01_000000_create_users_table.php',
            '--force' => true,
        ]);
        $this->runArtisan('migrate', [
            '--database' => $this->centralConnection,
            '--path' => 'database/migrations/central',
            '--force' => true,
        ]);

        $central = DB::connection($this->centralConnection);
        $this->assertTrue($central->getSchemaBuilder()->hasTable('plans'));
        $this->assertTrue($central->getSchemaBuilder()->hasTable('tenants'));
        $this->assertTrue($central->getSchemaBuilder()->hasTable('tenant_databases'));
        $this->assertTrue($central->getSchemaBuilder()->hasTable('tenant_users'));

        $tenantDatabaseColumns = $central->select("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'tenant_databases'");
        $columnNames = array_map(fn (object $column): string => $column->column_name, $tenantDatabaseColumns);
        $this->assertContains('credential_secret_ref', $columnNames);
        $this->assertNotContains('password', $columnNames);

        $foreignKeyCount = $central->selectOne("SELECT COUNT(*) AS aggregate FROM pg_constraint WHERE contype = 'f' AND conrelid IN ('tenants'::regclass, 'tenant_databases'::regclass, 'tenant_users'::regclass)");
        $this->assertGreaterThanOrEqual(4, (int) $foreignKeyCount->aggregate);

        $uniqueMembershipIndex = $central->selectOne("SELECT COUNT(*) AS aggregate FROM pg_indexes WHERE schemaname = current_schema() AND indexname = 'tenant_users_membership_unique'");
        $this->assertSame(1, (int) $uniqueMembershipIndex->aggregate);

        $this->runArtisan('migrate:rollback', [
            '--database' => $this->centralConnection,
            '--path' => 'database/migrations/central',
            '--force' => true,
        ]);
        $this->assertFalse($central->getSchemaBuilder()->hasTable('plans'));
        $this->assertTrue($central->getSchemaBuilder()->hasTable('users'));

        $this->runArtisan('migrate', [
            '--database' => $this->centralConnection,
            '--path' => 'database/migrations/central',
            '--force' => true,
        ]);

        $this->runArtisan('migrate', [
            '--database' => $this->tenantConnection,
            '--path' => 'database/migrations/2026_12_18_000000_create_labor_attendance_schema.php',
            '--force' => true,
        ]);
        $this->runArtisan('migrate', [
            '--database' => $this->tenantConnection,
            '--path' => 'database/migrations/tenant',
            '--force' => true,
        ]);

        $originalDefault = DB::getDefaultConnection();
        DB::setDefaultConnection($this->tenantConnection);

        try {
            (new LaborLawPolicySeeder)->run();
            (new LaborLawPolicySeeder)->run();
        } finally {
            DB::setDefaultConnection($originalDefault);
        }

        $tenant = DB::connection($this->tenantConnection);
        $branchId = (int) $tenant->table('branches')->insertGetId([
            'code' => 'PG-QA',
            'name' => 'PostgreSQL QA',
            'timezone' => 'America/Mexico_City',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([93001, 93002] as $employeeId) {
            $tenant->table('employees')->insert([
                'id' => $employeeId,
                'branch_id' => $branchId,
                'employee_code' => 'PG-QA-'.$employeeId,
                'name' => 'PostgreSQL QA '.$employeeId,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $policies = $tenant->table('labor_law_policies')->orderBy('effective_from')->get();
        $this->assertCount(2, $policies);
        $this->assertSame('LFT_MX_2026', $policies[0]->code);
        $this->assertSame('LFT_MX_2027', $policies[1]->code);
        $this->assertSame('2027-01-01', $policies[1]->effective_from);

        $invalidPolicy = (array) $policies[0];
        unset($invalidPolicy['id']);
        $invalidPolicy['code'] = 'PG_QA_INVALID_RANGE';
        $invalidPolicy['effective_from'] = '2027-01-02';
        $invalidPolicy['effective_to'] = '2027-01-01';
        $this->assertSqlState('23514', fn () => $tenant->table('labor_law_policies')->insert($invalidPolicy));

        $policyId = (int) $tenant->table('labor_law_policies')->where('code', 'LFT_MX_2026')->value('id');
        $workDate = '2039-01-01';

        try {
            $tenant->transaction(function () use ($tenant, $policyId, $workDate): void {
                $tenant->table('attendance_days')->insert([
                    'employee_id' => 93001,
                    'work_date' => $workDate,
                    'policy_id' => $policyId,
                    'timezone' => 'America/Mexico_City',
                    'worked_minutes' => -1,
                    'status' => 'present',
                ]);
            });
            $this->fail('A negative worked_minutes value should violate the PostgreSQL check constraint.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0] ?? null);
        }

        $this->assertSame(0, $tenant->table('attendance_days')->where('employee_id', 93001)->where('work_date', $workDate)->count());

        $punchKey = 'pg-qa-'.bin2hex(random_bytes(8));
        $punchId = $tenant->table('punches')->insertGetId([
            'employee_id' => 93001,
            'punched_at' => '2026-12-18 09:00:00+00:00',
            'direction' => 'in',
            'source' => 'web',
            'deduplication_key' => $punchKey,
            'created_at' => now(),
        ]);

        $this->assertSqlState('55000', fn () => $tenant->table('punches')->where('id', $punchId)->update([
            'punched_at' => '2026-12-18 10:00:00+00:00',
        ]));
        $this->assertSqlState('55000', fn () => $tenant->table('punches')->where('id', $punchId)->delete());
        $this->assertSame(1, $tenant->table('punches')->where('id', $punchId)->count());

        $rollbackDeduplicationKey = 'pg-qa-rollback-'.bin2hex(random_bytes(8));
        $rollbackPunchId = null;
        $tenant->beginTransaction();

        try {
            $rollbackPunchId = $tenant->table('punches')->insertGetId([
                'employee_id' => 93001,
                'punched_at' => '2026-12-19 09:00:00+00:00',
                'direction' => 'in',
                'source' => 'web',
                'deduplication_key' => $rollbackDeduplicationKey,
                'created_at' => now(),
            ]);

            try {
                $tenant->transaction(function () use ($tenant, $rollbackPunchId): void {
                    $tenant->table('punches')->where('id', $rollbackPunchId)->update([
                        'punched_at' => '2026-12-19 10:00:00+00:00',
                    ]);
                });
                $this->fail('A direct punch update should be rejected inside a transaction.');
            } catch (QueryException $exception) {
                $this->assertSame('55000', $exception->errorInfo[0] ?? null);
            }

            try {
                $tenant->transaction(function () use ($tenant, $rollbackPunchId): void {
                    $tenant->table('punches')->where('id', $rollbackPunchId)->delete();
                });
                $this->fail('A direct punch delete should be rejected inside a transaction.');
            } catch (QueryException $exception) {
                $this->assertSame('55000', $exception->errorInfo[0] ?? null);
            }

            $this->assertSame(1, $tenant->table('punches')->where('id', $rollbackPunchId)->count());
        } finally {
            $tenant->rollBack();
        }

        $this->assertSame(0, $tenant->table('punches')->where('deduplication_key', $rollbackDeduplicationKey)->count());

        $tenant->table('attendance_adjustments')->insert([
            'punch_id' => $punchId,
            'employee_id' => 93001,
            'adjusted_by_user_id' => 1,
            'original_punched_at' => '2026-12-18 09:00:00+00:00',
            'new_punched_at' => '2026-12-18 09:05:00+00:00',
            'reason' => 'PostgreSQL integration correction',
            'created_at' => now(),
        ]);
        $this->assertSame(1, $tenant->table('attendance_adjustments')->where('punch_id', $punchId)->count());

        $this->assertConcurrentDeduplication($this->postgresConnectionConfigFor($this->tenantConnection));
        $this->assertConnectionIsolation();
    }

    private function assertConcurrentDeduplication(array $connectionConfig): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('stream_socket_pair')) {
            $this->markTestSkipped('pcntl and Unix socket pairs are required for the concurrent PostgreSQL deduplication check.');
        }

        DB::purge($this->centralConnection);
        DB::purge($this->tenantConnection);
        $this->adminConnection = null;

        $deduplicationKey = 'pg-qa-race-'.bin2hex(random_bytes(8));
        $sockets = [];
        $childPids = [];

        for ($worker = 0; $worker < 2; $worker++) {
            $socketPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

            if ($socketPair === false) {
                $this->fail('Could not create worker synchronization sockets.');
            }

            $childPid = pcntl_fork();

            if ($childPid === -1) {
                $this->fail('Could not fork PostgreSQL deduplication worker.');
            }

            if ($childPid === 0) {
                fclose($socketPair[0]);

                foreach ($sockets as $existingSocket) {
                    fclose($existingSocket);
                }

                try {
                    $connection = $this->connect($connectionConfig);
                    fwrite($socketPair[1], "READY\n");
                    fgets($socketPair[1]);

                    $statement = $connection->prepare('INSERT INTO punches (employee_id, punched_at, direction, source, deduplication_key, created_at) VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP) ON CONFLICT (deduplication_key) DO NOTHING');
                    $statement->execute([93002, '2026-12-18 09:00:00+00:00', 'in', 'web', $deduplicationKey]);
                    fwrite($socketPair[1], $statement->rowCount()."\n");
                    fclose($socketPair[1]);
                    exit(0);
                } catch (Throwable $exception) {
                    fwrite($socketPair[1], 'ERROR '.$exception::class."\n");
                    fclose($socketPair[1]);
                    exit(1);
                }
            }

            fclose($socketPair[1]);
            $sockets[] = $socketPair[0];
            $childPids[] = $childPid;
        }

        foreach ($sockets as $socket) {
            $this->assertSame("READY\n", fgets($socket));
        }

        foreach ($sockets as $socket) {
            fwrite($socket, "GO\n");
        }

        $insertedRows = [];

        foreach ($sockets as $socket) {
            $result = trim((string) fgets($socket));
            $this->assertContains($result, ['0', '1'], 'Concurrent worker failed: '.$result);
            $insertedRows[] = (int) $result;
            fclose($socket);
        }

        foreach ($childPids as $childPid) {
            pcntl_waitpid($childPid, $status);
            $this->assertTrue(pcntl_wifexited($status));
            $this->assertSame(0, pcntl_wexitstatus($status));
        }

        $this->assertSame(1, array_sum($insertedRows));
        $this->assertSame(1, DB::connection($this->tenantConnection)->table('punches')->where('deduplication_key', $deduplicationKey)->count());
    }

    private function assertConnectionIsolation(): void
    {
        $originalDefault = DB::getDefaultConnection();

        try {
            DB::setDefaultConnection($this->centralConnection);
            $centralDatabase = DB::selectOne('SELECT current_database() AS database_name')->database_name;

            DB::setDefaultConnection($this->tenantConnection);
            $tenantDatabase = DB::selectOne('SELECT current_database() AS database_name')->database_name;

            DB::setDefaultConnection($this->centralConnection);
            $centralDatabaseAfterTenantSwitch = DB::selectOne('SELECT current_database() AS database_name')->database_name;
        } finally {
            DB::setDefaultConnection($originalDefault);
        }

        $this->assertNotSame($centralDatabase, $tenantDatabase);
        $this->assertSame($centralDatabase, $centralDatabaseAfterTenantSwitch);

        $database = (object) [
            'database_name' => config("database.connections.{$this->tenantConnection}.database"),
            'host' => config("database.connections.{$this->tenantConnection}.host"),
            'port' => config("database.connections.{$this->tenantConnection}.port"),
            'username' => config("database.connections.{$this->tenantConnection}.username"),
            'credential_secret_ref' => 'local-env:DB_PASSWORD',
            'sslmode' => config("database.connections.{$this->tenantConnection}.sslmode"),
        ];
        $manager = new TenantConnectionManager;
        $manager->activate($database);

        $this->assertSame($tenantDatabase, DB::connection('tenant')->selectOne('SELECT current_database() AS database_name')->database_name);

        $manager->release();

        $this->assertArrayNotHasKey('tenant', config('database.connections'));
        $this->assertSame($centralDatabase, DB::connection($this->centralConnection)->selectOne('SELECT current_database() AS database_name')->database_name);
    }

    private function assertSqlState(string $expectedState, callable $query): void
    {
        try {
            $query();
        } catch (QueryException $exception) {
            $this->assertSame($expectedState, $exception->errorInfo[0] ?? null);

            return;
        }

        $this->fail("Expected PostgreSQL SQLSTATE {$expectedState}.");
    }

    private function runArtisan(string $command, array $parameters): void
    {
        $exitCode = Artisan::call($command, $parameters);
        $this->assertSame(0, $exitCode, Artisan::output());
    }

    private function createDatabase(string $database): void
    {
        $this->adminConnection?->exec('CREATE DATABASE "'.$database.'"');
        $this->createdDatabases[] = $database;
    }

    private function configureConnection(string $connection, string $database): void
    {
        $config = $this->postgresConnectionConfig;
        $config['database'] = $database;
        $config['url'] = null;
        config(["database.connections.{$connection}" => $config]);
        DB::purge($connection);
    }

    private function postgresConnectionConfigFor(string $connection): array
    {
        return config("database.connections.{$connection}");
    }

    private function connect(array $config): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
            $config['host'],
            $config['port'],
            $config['database'],
            $config['sslmode'] ?? 'prefer',
        );

        return new PDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
        ]);
    }

    private function adminConnection(): PDO
    {
        if (! $this->adminConnection instanceof PDO) {
            $adminConfig = $this->postgresConnectionConfig;
            $adminConfig['database'] = 'postgres';
            $adminConfig['url'] = null;
            $this->adminConnection = $this->connect($adminConfig);
        }

        return $this->adminConnection;
    }

    private function dropCreatedDatabases(): void
    {
        if ($this->createdDatabases === []) {
            return;
        }

        foreach (array_reverse($this->createdDatabases) as $database) {
            $this->adminConnection()->exec('DROP DATABASE IF EXISTS "'.$database.'" WITH (FORCE)');
        }

        $this->createdDatabases = [];
        $this->adminConnection = null;
    }
}
