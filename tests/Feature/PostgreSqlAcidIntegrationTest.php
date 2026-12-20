<?php

namespace Tests\Feature;

use App\Models\TenantDatabase;
use App\Services\PlanLimitService;
use App\Services\Tenancy\TenantDatabaseOwnershipException;
use App\Services\Tenancy\TenantPolicyConfigurationException;
use App\Services\Tenancy\TenantProvisioner;
use App\Services\TenantConnectionManager;
use Database\Seeders\LaborLawPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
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

    public function test_attendance_reporting_migration_preserves_postgres_constraints_and_history(): void
    {
        foreach ([
            'database/migrations/2026_12_18_000000_create_labor_attendance_schema.php',
            'database/migrations/tenant/2026_12_19_061553_add_kiosk_pin_ingestion_to_tenant_schema.php',
            'database/migrations/tenant/2026_12_19_063953_add_tenant_workforce_schema.php',
        ] as $path) {
            $this->runArtisan('migrate', [
                '--database' => $this->tenantConnection,
                '--path' => $path,
                '--force' => true,
            ]);
        }

        $tenant = DB::connection($this->tenantConnection);
        $originalDefault = DB::getDefaultConnection();
        DB::setDefaultConnection($this->tenantConnection);

        try {
            (new LaborLawPolicySeeder)->run();
            $policyId = (int) $tenant->table('labor_law_policies')->where('code', 'LFT_MX_2026')->value('id');
            $tenant->table('attendance_days')->insert([
                'employee_id' => 93001,
                'work_date' => '2026-12-19',
                'policy_id' => $policyId,
                'timezone' => 'America/Mexico_City',
                'worked_minutes' => 480,
                'status' => 'present',
            ]);
            $legacyAdjustmentId = $tenant->table('attendance_adjustments')->insertGetId([
                'employee_id' => 93001,
                'adjusted_by_user_id' => 1,
                'new_punched_at' => '2026-12-19 09:00:00',
                'reason' => 'Legacy correction',
            ]);

            $migration = require base_path('database/migrations/tenant/2026_12_20_152159_add_attendance_reporting_schema.php');
            $migration->up();
            $day = $tenant->table('attendance_days')->first();
            $this->assertSame(480, $day->worked_minutes);
            $this->assertFalse($day->is_payroll_ready);
            $this->assertTrue($day->requires_recalc);
            $this->assertNull($day->base_minutes);
            $this->assertNull($day->remainder_microseconds);
            $this->assertSame('Legacy correction', $tenant->table('attendance_adjustments')->value('reason'));
            $this->assertNull($tenant->table('attendance_adjustments')->where('id', $legacyAdjustmentId)->value('punch_id'));
            $this->assertFalse($tenant->selectOne("SELECT convalidated FROM pg_constraint WHERE conrelid = 'attendance_adjustments'::regclass AND conname = 'attendance_adjustments_kind_check'")->convalidated);
            $settings = $tenant->table('tenant_attendance_settings')->sole();
            $this->assertSame('week_start_date', $settings->transition_week_rule);
            $this->assertSame('legal_cap', $settings->overtime_mode);

            $tenant->table('tenant_attendance_settings')->where('id', 1)->update([
                'transition_week_rule' => 'strict_jan1',
                'overtime_mode' => 'contract_shift',
            ]);
            $tenant->table('attendance_days')->update([
                'policy_id' => null,
                'is_payroll_ready' => true,
                'requires_recalc' => false,
                'remainder_microseconds' => -59999999,
                'incidents' => json_encode(['missing_exit']),
            ]);
            $migration->up();
            $day = $tenant->table('attendance_days')->first();
            $this->assertNull($day->policy_id);
            $this->assertSame('present', $day->status);
            $this->assertTrue($day->is_payroll_ready);
            $this->assertSame(-59999999, $day->remainder_microseconds);
            $this->assertSame(['missing_exit'], json_decode($day->incidents, true));
            $settings = $tenant->table('tenant_attendance_settings')->sole();
            $this->assertSame('strict_jan1', $settings->transition_week_rule);
            $this->assertSame('contract_shift', $settings->overtime_mode);
            $this->assertSqlState('23514', fn () => $tenant->table('tenant_attendance_settings')->where('id', 1)->update(['overtime_mode' => 'invalid']));
            $this->assertSqlState('23514', fn () => $tenant->table('tenant_attendance_settings')->where('id', 1)->update(['transition_week_rule' => 'invalid']));
            $this->assertSqlState('23514', fn () => $tenant->table('tenant_attendance_settings')->insert(['id' => 2]));

            $tenant->table('attendance_days')->update(['status' => 'incomplete', 'is_payroll_ready' => false]);
            $this->assertSqlState('23514', fn () => $tenant->table('attendance_days')->update(['status' => 'unknown']));
            $this->assertSqlState('23514', fn () => $tenant->table('attendance_days')->update(['worked_minutes' => -1]));
            $this->assertSqlState('23514', fn () => $tenant->table('attendance_days')->update(['remainder_microseconds' => 60000000]));
            $this->assertSqlState('23503', fn () => $tenant->table('attendance_days')->update(['branch_id' => 999]));
            $this->assertSqlState('23503', fn () => $tenant->table('attendance_days')->update(['policy_id' => 999]));
            $this->assertSqlState('23505', fn () => $tenant->table('attendance_days')->insert([
                'employee_id' => 93001,
                'work_date' => '2026-12-19',
                'timezone' => 'America/Mexico_City',
                'status' => 'incomplete',
            ]));

            $branchId = $tenant->table('branches')->insertGetId(['code' => 'PG-ATTENDANCE', 'name' => 'PostgreSQL attendance']);
            $tenant->table('employees')->insert([
                'id' => 93001,
                'branch_id' => $branchId,
                'employee_code' => 'PG-ATTENDANCE',
                'name' => 'PostgreSQL attendance',
            ]);
            $punchId = $tenant->table('punches')->insertGetId([
                'employee_id' => 93001,
                'punched_at' => '2026-12-19 08:00:00',
                'direction' => 'in',
                'source' => 'web',
                'deduplication_key' => 'pg-attendance-punch',
            ]);
            $punchAdjustmentId = $tenant->table('attendance_adjustments')->insertGetId([
                'employee_id' => 93001,
                'adjusted_by_user_id' => 1,
                'punch_id' => $punchId,
                'new_punched_at' => '2026-12-19 08:10:00',
                'reason' => 'Punch correction',
            ]);
            $this->assertSame($punchId, $tenant->table('attendance_adjustments')->where('id', $punchAdjustmentId)->value('punch_id'));
            $adjustmentId = $tenant->table('attendance_adjustments')->insertGetId([
                'employee_id' => 93001,
                'adjusted_by_user_id' => 1,
                'work_date' => '2026-12-19',
                'delta_minutes' => -30,
                'reason' => 'Daily correction',
            ]);
            $otherPunchId = $tenant->table('punches')->insertGetId([
                'employee_id' => 93001,
                'punched_at' => '2026-12-19 17:00:00',
                'direction' => 'out',
                'source' => 'web',
                'deduplication_key' => 'pg-attendance-punch-2',
            ]);
            $daily = ['employee_id' => 93001, 'adjusted_by_user_id' => 1, 'work_date' => '2026-12-19', 'delta_minutes' => 10, 'reason' => 'Correction'];
            $punch = ['employee_id' => 93001, 'adjusted_by_user_id' => 1, 'punch_id' => $punchId, 'new_punched_at' => '2026-12-19 08:10:00', 'reason' => 'Correction'];
            foreach ([
                array_replace($daily, ['employee_id' => 93002, 'supersedes_adjustment_id' => $adjustmentId]),
                array_replace($daily, ['work_date' => '2026-12-20', 'supersedes_adjustment_id' => $adjustmentId]),
                array_replace($daily, ['supersedes_adjustment_id' => $punchAdjustmentId]),
                array_replace($punch, ['supersedes_adjustment_id' => $adjustmentId]),
                array_replace($punch, ['employee_id' => 93002, 'supersedes_adjustment_id' => $punchAdjustmentId]),
                array_replace($punch, ['punch_id' => $otherPunchId, 'supersedes_adjustment_id' => $punchAdjustmentId]),
                array_replace($punch, ['supersedes_adjustment_id' => $legacyAdjustmentId]),
            ] as $invalid) {
                $this->assertSqlState('23514', fn () => $tenant->table('attendance_adjustments')->insert($invalid));
            }
            $tenant->statement('ALTER TABLE attendance_adjustments DISABLE TRIGGER attendance_adjustments_predecessor');
            try {
                foreach ([
                    array_replace($daily, ['employee_id' => 93002, 'supersedes_adjustment_id' => $adjustmentId]),
                    array_replace($daily, ['work_date' => '2026-12-20', 'supersedes_adjustment_id' => $adjustmentId]),
                    array_replace($daily, ['supersedes_adjustment_id' => $punchAdjustmentId]),
                    array_replace($punch, ['supersedes_adjustment_id' => $adjustmentId]),
                    array_replace($punch, ['punch_id' => $otherPunchId, 'supersedes_adjustment_id' => $punchAdjustmentId]),
                ] as $invalid) {
                    $this->assertSqlState('23503', fn () => $tenant->table('attendance_adjustments')->insert($invalid));
                }
            } finally {
                $tenant->statement('ALTER TABLE attendance_adjustments ENABLE TRIGGER attendance_adjustments_predecessor');
            }
            $this->assertSqlState('55000', fn () => $tenant->table('attendance_adjustments')->where('id', $legacyAdjustmentId)->update(['reason' => 'Altered legacy']));
            $this->assertSqlState('55000', fn () => $tenant->table('attendance_adjustments')->where('id', $legacyAdjustmentId)->delete());
            $this->assertSqlState('55000', fn () => $tenant->table('attendance_adjustments')->where('id', $adjustmentId)->update(['reason' => 'Altered']));
            $this->assertSqlState('55000', fn () => $tenant->table('attendance_adjustments')->where('id', $adjustmentId)->delete());
            $this->assertSqlState('23514', fn () => $tenant->table('attendance_adjustments')->insert([
                'employee_id' => 93001,
                'adjusted_by_user_id' => 1,
                'new_punched_at' => '2026-12-19 09:00:00',
                'reason' => 'New unlinked correction',
            ]));
            $this->assertSqlState('23503', fn () => $tenant->table('attendance_adjustments')->insert([
                'employee_id' => 93001,
                'adjusted_by_user_id' => 1,
                'work_date' => '2026-12-19',
                'delta_minutes' => 10,
                'supersedes_adjustment_id' => 999,
                'reason' => 'Missing predecessor',
            ]));
            $this->assertSqlState('23514', fn () => $tenant->table('attendance_adjustments')->insert([
                'id' => 99999,
                'employee_id' => 93001,
                'adjusted_by_user_id' => 1,
                'work_date' => '2026-12-19',
                'delta_minutes' => 10,
                'supersedes_adjustment_id' => 99999,
                'reason' => 'Self predecessor',
            ]));
            $this->assertSqlState('23503', fn () => $tenant->table('attendance_adjustments')->insert([
                $daily + ['id' => 88881, 'supersedes_adjustment_id' => 88882],
                $daily + ['id' => 88882, 'supersedes_adjustment_id' => 88881],
            ]));
            $writer = $this->connect($this->postgresConnectionConfigFor($this->tenantConnection));
            $competitor = $this->connect($this->postgresConnectionConfigFor($this->tenantConnection));
            $competitor->exec("SET lock_timeout = '250ms'");
            $insert = 'INSERT INTO attendance_adjustments (employee_id, adjusted_by_user_id, work_date, delta_minutes, reason, supersedes_adjustment_id) VALUES (?, ?, ?, ?, ?, ?) RETURNING id';
            $values = [93001, 1, '2026-12-19', 10, 'Revised correction', $adjustmentId];
            $writer->beginTransaction();
            try {
                $firstInsert = $writer->prepare($insert);
                $firstInsert->execute($values);
                $successorId = (int) $firstInsert->fetchColumn();
                $this->assertPdoSqlState('55P03', fn () => $competitor->prepare($insert)->execute($values));
                $writer->commit();
            } finally {
                if ($writer->inTransaction()) {
                    $writer->rollBack();
                }
            }
            $this->assertPdoSqlState('23505', fn () => $competitor->prepare($insert)->execute($values));
            $writer = null;
            $competitor = null;
            $this->assertSame(-30, $tenant->table('attendance_adjustments')->where('id', $adjustmentId)->value('delta_minutes'));
            $this->assertSame($adjustmentId, $tenant->table('attendance_adjustments')->where('id', $successorId)->value('supersedes_adjustment_id'));
            $this->assertSqlState('23505', fn () => $tenant->table('attendance_adjustments')->insert($daily + ['supersedes_adjustment_id' => $adjustmentId]));
            $tenant->table('attendance_adjustments')->insert($punch + ['supersedes_adjustment_id' => $punchAdjustmentId]);
            $this->assertSqlState('23505', fn () => $tenant->table('attendance_adjustments')->insert($punch + ['supersedes_adjustment_id' => $punchAdjustmentId]));
            $this->assertSame(1, (int) $tenant->selectOne("SELECT COUNT(*) AS aggregate FROM pg_trigger WHERE tgname = 'punches_immutable' AND NOT tgisinternal")->aggregate);
        } finally {
            DB::setDefaultConnection($originalDefault);
        }
    }

    public function test_attendance_lock_guard_preserves_legacy_and_allows_locked_cascades(): void
    {
        foreach ([
            'database/migrations/2026_12_18_000000_create_labor_attendance_schema.php',
            'database/migrations/tenant/2026_12_19_061553_add_kiosk_pin_ingestion_to_tenant_schema.php',
            'database/migrations/tenant/2026_12_19_063953_add_tenant_workforce_schema.php',
        ] as $path) {
            $this->runArtisan('migrate', [
                '--database' => $this->tenantConnection,
                '--path' => $path,
                '--force' => true,
            ]);
        }

        $tenant = DB::connection($this->tenantConnection);
        $originalDefault = DB::getDefaultConnection();
        DB::setDefaultConnection($this->tenantConnection);

        try {
            (new LaborLawPolicySeeder)->run();
            $policyId = (int) $tenant->table('labor_law_policies')->where('code', 'LFT_MX_2026')->value('id');
            $tenant->table('attendance_days')->insert([
                'employee_id' => 93001,
                'work_date' => '2026-12-19',
                'policy_id' => $policyId,
                'timezone' => 'America/Mexico_City',
                'status' => 'present',
                'is_locked' => true,
            ]);
            $migration = require base_path('database/migrations/tenant/2026_12_20_152159_add_attendance_reporting_schema.php');
            $migration->up();
            $migration->up();
            $legacy = $tenant->table('attendance_days')->where('employee_id', 93001)->first();
            $this->assertTrue($legacy->is_locked);
            $this->assertFalse($legacy->is_payroll_ready);
            $this->assertTrue($legacy->requires_recalc);
            $tenant->table('attendance_days')->where('employee_id', 93001)->update(['requires_recalc' => false]);
            $tenant->table('attendance_days')->where('employee_id', 93001)->update(['requires_recalc' => true]);
            $this->assertTrue($tenant->table('attendance_days')->where('employee_id', 93001)->value('requires_recalc'));

            $base = [
                'employee_id' => 93002,
                'work_date' => '2026-12-19',
                'timezone' => 'America/Mexico_City',
                'is_locked' => true,
            ];
            $invalidStates = [
                ['is_payroll_ready' => false, 'requires_recalc' => false, 'status' => 'present'],
                ['is_payroll_ready' => true, 'requires_recalc' => true, 'status' => 'present'],
                ['is_payroll_ready' => true, 'requires_recalc' => false, 'status' => 'incomplete'],
            ];
            foreach ($invalidStates as $state) {
                $this->assertSqlState('23514', fn () => $tenant->table('attendance_days')->insert($base + $state));
            }

            $tenant->table('attendance_days')->insert($base + [
                'is_payroll_ready' => true,
                'requires_recalc' => false,
                'status' => 'present',
                'incidents' => json_encode(['codes' => [], 'applied_limits' => ['weekly' => 2880]]),
            ]);
            $tenant->table('attendance_days')->where('employee_id', 93002)->update([
                'requires_recalc' => true,
                'incidents' => json_encode(['codes' => ['locked_cascade_delta'], 'applied_limits' => ['weekly' => 2880]]),
            ]);
            $this->assertTrue($tenant->table('attendance_days')->where('employee_id', 93002)->value('requires_recalc'));
            foreach ([
                ['worked_minutes' => 10],
                ['base_minutes' => 10],
                ['status' => 'incomplete'],
                ['is_payroll_ready' => false],
                ['remainder_microseconds' => 1],
                ['updated_at' => '2026-12-20 12:00:00'],
                ['incidents' => json_encode(['codes' => ['x'], 'applied_limits' => ['weekly' => 3000]])],
                ['incidents' => json_encode(['codes' => ['x']])],
            ] as $snapshotChange) {
                $this->assertSqlState('55000', fn () => $tenant->table('attendance_days')->where('employee_id', 93002)->update($snapshotChange));
            }
            $tenant->table('attendance_days')->where('employee_id', 93002)->update(['is_locked' => false]);

            foreach ($invalidStates as $state) {
                $tenant->table('attendance_days')->where('employee_id', 93002)->update($state);
                $this->assertSqlState('23514', fn () => $tenant->table('attendance_days')->where('employee_id', 93002)->update(['is_locked' => true]));
            }

            $tenant->table('attendance_days')->where('employee_id', 93002)->update([
                'is_locked' => true,
                'is_payroll_ready' => true,
                'requires_recalc' => false,
                'status' => 'present',
            ]);
            $this->assertTrue($tenant->table('attendance_days')->where('employee_id', 93002)->value('is_locked'));

            (require base_path('database/migrations/tenant/2026_12_20_154935_create_attendance_recalculation_requests_table.php'))->up();
            $branchId = $tenant->table('branches')->insertGetId(['code' => 'PG-LOCK', 'name' => 'Lock guard']);
            $employeeId = $tenant->table('employees')->insertGetId([
                'branch_id' => $branchId, 'employee_code' => 'PG-LOCK', 'name' => 'Lock guard',
            ]);
            $punchId = $tenant->table('punches')->insertGetId([
                'employee_id' => $employeeId, 'punched_at' => '2026-12-19 15:00:00+00',
                'direction' => 'in', 'source' => 'web', 'deduplication_key' => 'pg-lock-guard',
            ]);
            $tenant->table('attendance_recalculation_requests')->insert([
                'employee_id' => $employeeId, 'punch_id' => $punchId, 'status' => 'pending',
            ]);
            $pendingDay = [
                'employee_id' => $employeeId, 'work_date' => '2026-12-19',
                'timezone' => 'America/Mexico_City', 'status' => 'present', 'is_payroll_ready' => true, 'requires_recalc' => false,
            ];
            $this->assertSqlState('23514', fn () => $tenant->table('attendance_days')->insert($pendingDay + ['is_locked' => true]));
            $tenant->table('attendance_days')->insert($pendingDay + ['is_locked' => false]);
            $this->assertSqlState('23514', fn () => $tenant->table('attendance_days')->where('employee_id', $employeeId)->update(['is_locked' => true]));
            $tenant->table('attendance_recalculation_requests')->where('punch_id', $punchId)->update(['status' => 'completed']);
            $tenant->table('attendance_days')->where('employee_id', $employeeId)->update(['is_locked' => true]);
            $this->assertTrue($tenant->table('attendance_days')->where('employee_id', $employeeId)->value('is_locked'));
        } finally {
            DB::setDefaultConnection($originalDefault);
        }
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
        $this->createdDatabases[] = $databaseName;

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

        $this->assertTrue($provisioner->provision($tenantDatabase));
        $this->assertNotNull($tenantDatabase->fresh()->schema_version);
        $publishedOperationId = $tenantDatabase->fresh()->operation_id;
        $this->assertNotNull($publishedOperationId);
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

        $this->assertSame(TenantProvisioner::SCHEMA_VERSION, $tenantDatabase->fresh()->schema_version);
        $this->assertSame($publishedOperationId, $tenantDatabase->fresh()->operation_id);
        $this->configureConnection('tenant_provisioning_assertion', $databaseName);
        $tenantAfterPartialFailure = DB::connection('tenant_provisioning_assertion');
        $this->assertSame(0, $tenantAfterPartialFailure->table('labor_law_policies')->count());
        DB::purge('tenant_provisioning_assertion');

        config([
            'tenancy.labor_policies.2026' => json_encode($policyValues),
            'tenancy.labor_policies.2027' => json_encode($policyValues),
        ]);

        $this->assertFalse($provisioner->provision($tenantDatabase->fresh()));
        $this->assertNotSame($publishedOperationId, $tenantDatabase->fresh()->operation_id);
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
        $this->assertSame('2026_12_20_155848_create_tenant_daily_attendance_caps_table', $tenantDatabase->fresh()->schema_version);
        $this->assertSame(720, $tenant->table('tenant_daily_attendance_caps')->where('year', 2027)->value('cap_minutes'));
        $this->assertSqlState('23514', fn () => $tenant->table('tenant_daily_attendance_caps')->where('year', 2027)->update(['cap_minutes' => 721]));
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

    public function test_provisioning_refuses_an_unowned_existing_database_without_changing_it(): void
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

        $databaseName = 'relojchecador_qa_foreign_'.bin2hex(random_bytes(5)).'_test';
        $this->createDatabase($databaseName);
        $this->configureConnection('tenant_foreign_assertion', $databaseName);
        DB::connection('tenant_foreign_assertion')->statement('CREATE TABLE preserve_me (id integer PRIMARY KEY)');
        DB::purge('tenant_foreign_assertion');

        $central = DB::connection($this->centralConnection);
        $tenantId = (int) $central->table('tenants')->insertGetId([
            'name' => 'Foreign database QA',
            'slug' => 'foreign-database-qa-'.bin2hex(random_bytes(4)),
            'status' => 'provisioning',
            'timezone' => 'America/Mexico_City',
            'created_at' => now(),
            'updated_at' => now(),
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

        try {
            $provisioner = app(TenantProvisioner::class);
            $provisioner->provision($tenantDatabase);
            $this->fail('Provisioning must reject a database without a matching ownership marker.');
        } catch (TenantDatabaseOwnershipException $exception) {
            $this->assertStringContainsString('left unchanged', $exception->getMessage());
        }

        try {
            app(TenantProvisioner::class)->databaseExists($tenantDatabase);
            $this->fail('An unowned database must not be reported as a tenant database.');
        } catch (TenantDatabaseOwnershipException) {
        }

        $this->assertNull($tenantDatabase->fresh()->schema_version);
        $this->assertNull($tenantDatabase->fresh()->operation_id);
        $this->configureConnection('tenant_foreign_assertion', $databaseName);
        $this->assertTrue(DB::connection('tenant_foreign_assertion')->getSchemaBuilder()->hasTable('preserve_me'));
        DB::purge('tenant_foreign_assertion');
    }

    public function test_concurrent_provisioning_serializes_and_publishes_one_complete_operation(): void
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

        $databaseName = 'relojchecador_qa_concurrent_'.bin2hex(random_bytes(5)).'_test';
        $this->createdDatabases[] = $databaseName;
        $central = DB::connection($this->centralConnection);
        $tenantId = (int) $central->table('tenants')->insertGetId([
            'name' => 'Concurrent provisioning QA',
            'slug' => 'concurrent-provisioning-qa-'.bin2hex(random_bytes(4)),
            'status' => 'provisioning',
            'timezone' => 'America/Mexico_City',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        TenantDatabase::on($this->centralConnection)->create([
            'tenant_id' => $tenantId,
            'database_name' => $databaseName,
            'host' => $this->postgresConnectionConfig['host'],
            'port' => $this->postgresConnectionConfig['port'],
            'username' => $this->postgresConnectionConfig['username'],
            'credential_secret_ref' => 'local-env:DB_PASSWORD',
            'sslmode' => $this->postgresConnectionConfig['sslmode'] ?? 'prefer',
            'is_active' => true,
        ]);

        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $this->postgresConnectionConfig['host'],
            'DB_PORT' => (string) $this->postgresConnectionConfig['port'],
            'DB_DATABASE' => $central->getDatabaseName(),
            'DB_USERNAME' => (string) $this->postgresConnectionConfig['username'],
            'DB_PASSWORD' => (string) $this->postgresConnectionConfig['password'],
            'DB_SSLMODE' => (string) ($this->postgresConnectionConfig['sslmode'] ?? 'prefer'),
            'DB_URL' => null,
        ];
        $processes = [];

        foreach ([1, 2] as $_) {
            $process = new Process(
                [PHP_BINARY, base_path('artisan'), 'tenants:provision', (string) $tenantId],
                base_path(),
                $environment,
            );
            $process->setTimeout(120);
            $process->start();
            $processes[] = $process;
        }

        foreach ($processes as $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        }

        $tenantDatabase = TenantDatabase::on($this->centralConnection)->where('tenant_id', $tenantId)->firstOrFail();
        $this->assertSame(TenantProvisioner::SCHEMA_VERSION, $tenantDatabase->schema_version);
        $this->assertNotNull($tenantDatabase->operation_id);

        $this->assertSame(
            sprintf('reloj-checador:tenant:%d', $tenantId),
            $this->adminConnection()->query(
                'SELECT shobj_description(oid, \'pg_database\') FROM pg_database WHERE datname = '.$this->adminConnection()->quote($databaseName),
            )->fetchColumn(),
        );
    }

    public function test_concurrent_user_quota_allocations_do_not_exceed_the_plan(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('stream_socket_pair')) {
            $this->markTestSkipped('pcntl and Unix socket pairs are required for the concurrent quota check.');
        }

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
        $planId = $central->table('plans')->insertGetId([
            'code' => 'CONCURRENT_QUOTA', 'name' => 'Concurrent quota',
            'limits' => json_encode(['max_users' => 1]), 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $tenantId = $central->table('tenants')->insertGetId([
            'name' => 'Quota QA', 'slug' => 'quota-qa', 'plan_id' => $planId,
            'status' => 'active', 'timezone' => 'America/Mexico_City',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $userIds = [];
        foreach (['one', 'two'] as $name) {
            $userIds[] = $central->table('users')->insertGetId([
                'name' => $name, 'email' => $name.'@quota.test', 'password' => 'not-used',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        unset($central);
        DB::purge($this->centralConnection);
        $this->adminConnection = null;
        $sockets = [];
        $children = [];
        foreach ($userIds as $userId) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $this->assertNotFalse($pair);
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                fclose($pair[0]);
                foreach ($sockets as $socket) {
                    fclose($socket);
                }
                try {
                    DB::setDefaultConnection($this->centralConnection);
                    fwrite($pair[1], "READY\n");
                    fgets($pair[1]);
                    DB::transaction(function () use ($tenantId, $userId): void {
                        app(PlanLimitService::class)->assertCanAddUser((int) $tenantId);
                        DB::table('tenant_users')->insert([
                            'tenant_id' => $tenantId, 'user_id' => $userId, 'role' => 'employee',
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    });
                    fwrite($pair[1], "created\n");
                } catch (HttpException $exception) {
                    if ($exception->getStatusCode() !== 409) {
                        fwrite($pair[1], 'ERROR HTTP '.$exception->getStatusCode()."\n");
                        exit(1);
                    }
                    fwrite($pair[1], "limit\n");
                } catch (Throwable $exception) {
                    fwrite($pair[1], 'ERROR '.$exception::class."\n");
                    exit(1);
                }
                fclose($pair[1]);
                exit(0);
            }
            fclose($pair[1]);
            stream_set_timeout($pair[0], 30);
            $sockets[] = $pair[0];
            $children[] = $pid;
        }

        foreach ($sockets as $socket) {
            $this->assertSame("READY\n", fgets($socket));
        }
        foreach ($sockets as $socket) {
            fwrite($socket, "GO\n");
        }
        $results = [];
        foreach ($sockets as $socket) {
            $results[] = trim((string) fgets($socket));
            fclose($socket);
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status));
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        sort($results);
        $this->assertSame(['created', 'limit'], $results);
        $this->assertSame(1, DB::connection($this->centralConnection)->table('tenant_users')->where('tenant_id', $tenantId)->count());
    }

    public function test_tenant_connection_state_is_restored_after_a_failed_tenant_switch(): void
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
        $originalDefault = DB::getDefaultConnection();
        DB::setDefaultConnection($this->centralConnection);
        $originalConfig = config('database.connections.tenant');
        $manager = new TenantConnectionManager;
        $unavailableTenant = $this->registerConnectionTestDatabase('reloj_missing_'.bin2hex(random_bytes(4)));

        try {
            try {
                $manager->activate($unavailableTenant);
                $this->fail('Activating an unavailable tenant database must throw.');
            } catch (PDOException) {
            } finally {
                $manager->release();
            }

            $this->assertSame($originalConfig, config('database.connections.tenant'));

            $tenant = $this->registerConnectionTestDatabase(config("database.connections.{$this->tenantConnection}.database"));

            $manager->activate($tenant);
            $this->assertSame(
                $tenant->database_name,
                DB::connection('tenant')->selectOne('SELECT current_database() AS database_name')->database_name,
            );
            $manager->release();

            $this->assertSame($originalConfig, config('database.connections.tenant'));
        } finally {
            $manager->release();
            DB::setDefaultConnection($originalDefault);
        }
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

        $database = $this->registerConnectionTestDatabase(config("database.connections.{$this->tenantConnection}.database"));
        $manager = new TenantConnectionManager;
        DB::setDefaultConnection($this->centralConnection);
        try {
            $manager->activate($database);
            $this->assertSame($tenantDatabase, DB::connection('tenant')->selectOne('SELECT current_database() AS database_name')->database_name);
        } finally {
            $manager->release();
            DB::setDefaultConnection($originalDefault);
        }

        $this->assertArrayNotHasKey('tenant', config('database.connections'));
        $this->assertSame($centralDatabase, DB::connection($this->centralConnection)->selectOne('SELECT current_database() AS database_name')->database_name);
    }

    private function registerConnectionTestDatabase(string $databaseName): object
    {
        $central = DB::connection($this->centralConnection);
        $tenantId = $central->table('tenants')->insertGetId([
            'name' => 'Connection QA',
            'slug' => 'connection-qa-'.bin2hex(random_bytes(6)),
            'status' => 'active',
            'timezone' => 'America/Mexico_City',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $id = $central->table('tenant_databases')->insertGetId([
            'tenant_id' => $tenantId,
            'database_name' => $databaseName,
            'host' => $this->postgresConnectionConfig['host'],
            'port' => $this->postgresConnectionConfig['port'],
            'username' => $this->postgresConnectionConfig['username'],
            'credential_secret_ref' => 'local-env:DB_PASSWORD',
            'sslmode' => $this->postgresConnectionConfig['sslmode'] ?? 'prefer',
            'schema_version' => TenantProvisioner::SCHEMA_VERSION,
            'operation_id' => '1c6b8ee4-937a-4da6-83d7-c903151b1f02',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $central->table('tenant_databases')->where('id', $id)->first();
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

    private function assertPdoSqlState(string $expectedState, callable $query): void
    {
        try {
            $query();
        } catch (PDOException $exception) {
            $this->assertSame($expectedState, $exception->getCode());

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
