<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TenantConnectionManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TenantWorkforceManagementTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_FIXTURE_CONNECTION = 'tenant_workforce_fixture';

    private string $tenantDatabasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $migration = require base_path('database/migrations/central/2026_12_18_000001_create_control_plane_schema.php');
        $migration->up();
        (require base_path('database/migrations/central/2026_12_20_173506_add_operation_id_to_tenant_databases.php'))->up();

        $tenantDatabasePath = tempnam(sys_get_temp_dir(), 'tenant-workforce-');

        if ($tenantDatabasePath === false) {
            throw new \RuntimeException('Could not create the tenant database fixture.');
        }

        $this->tenantDatabasePath = $tenantDatabasePath;
        $this->migrateTenantFixture();

        config([
            'database.connections.pgsql.driver' => 'sqlite',
            'database.connections.pgsql.database' => $this->tenantDatabasePath,
            'database.connections.pgsql.url' => null,
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge(self::TENANT_FIXTURE_CONNECTION);
        unlink($this->tenantDatabasePath);

        parent::tearDown();
    }

    public function test_tenant_admin_can_create_update_and_change_branch_status(): void
    {
        $user = $this->createTenantUser();

        $this->actingAs($user)->post(route('tenant.branches.store'), [
            'code' => 'NORTE',
            'name' => 'Sucursal Norte',
            'timezone' => 'America/Tijuana',
            'address' => 'Av. Central 100',
            'is_active' => '1',
        ])->assertRedirect();

        $tenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $branch = $tenant->table('branches')->where('code', 'NORTE')->first();
        $this->assertNotNull($branch);
        $this->assertSame('Sucursal Norte', $branch->name);
        $this->assertSame('America/Tijuana', $branch->timezone);
        $this->assertSame(1, (int) $branch->is_active);

        $this->actingAs($user)->put(route('tenant.branches.update', $branch->id), [
            'code' => 'NORTE',
            'name' => 'Sucursal Norte Actualizada',
            'timezone' => '',
            'address' => 'Av. Central 200',
            'is_active' => '0',
        ])->assertRedirect();

        $branch = $tenant->table('branches')->where('id', $branch->id)->first();
        $this->assertSame('Sucursal Norte Actualizada', $branch->name);
        $this->assertNull($branch->timezone);
        $this->assertSame(0, (int) $branch->is_active);

        $this->actingAs($user)->patch(route('tenant.branches.state', $branch->id), [
            'is_active' => '1',
        ])->assertRedirect(route('tenant.branches.index'));

        $this->assertSame(1, (int) $tenant->table('branches')->where('id', $branch->id)->value('is_active'));
    }

    public function test_tenant_admin_can_create_and_update_employee_with_a_hashed_rotatable_pin(): void
    {
        $user = $this->createTenantUser();
        $firstBranchId = $this->createBranch('NORTE', 'Sucursal Norte');
        $secondBranchId = $this->createBranch('SUR', 'Sucursal Sur');

        $this->actingAs($user)->post(route('tenant.employees.store'), [
            'branch_id' => $firstBranchId,
            'employee_code' => 'E-0042',
            'name' => 'Ana Torres',
            'email' => 'ana@example.test',
            'phone' => '5550000042',
            'pin' => '1234',
            'hired_at' => '2026-01-15',
            'is_active' => '1',
        ])->assertRedirect();

        $tenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $employee = $tenant->table('employees')->where('employee_code', 'E-0042')->first();
        $this->assertNotNull($employee);
        $this->assertSame($firstBranchId, (int) $employee->branch_id);
        $this->assertSame('Ana Torres', $employee->name);
        $this->assertTrue(Hash::check('1234', $employee->pin_hash));
        $this->assertNotSame('1234', $employee->pin_hash);
        $this->assertStringNotContainsString('1234', $employee->pin_hash);

        $this->actingAs($user)->put(route('tenant.employees.update', $employee->id), [
            'branch_id' => $firstBranchId,
            'employee_code' => 'E-0042',
            'name' => 'Ana Torres',
            'email' => 'ana@example.test',
            'phone' => '5550000042',
            'pin' => '',
            'hired_at' => '2026-01-15',
            'is_active' => '1',
        ])->assertRedirect();

        $employee = $tenant->table('employees')->where('employee_code', 'E-0042')->first();
        $this->assertTrue(Hash::check('1234', $employee->pin_hash));

        $this->actingAs($user)->put(route('tenant.employees.update', $employee->id), [
            'branch_id' => $secondBranchId,
            'employee_code' => 'E-0042',
            'name' => 'Ana Torres Actualizada',
            'email' => 'ana@example.test',
            'phone' => '5550000043',
            'pin' => '5678',
            'hired_at' => '2026-01-15',
            'is_active' => '0',
        ])->assertRedirect();

        $updatedEmployee = $tenant->table('employees')->where('id', $employee->id)->first();
        $this->assertSame($secondBranchId, (int) $updatedEmployee->branch_id);
        $this->assertSame('Ana Torres Actualizada', $updatedEmployee->name);
        $this->assertSame(0, (int) $updatedEmployee->is_active);
        $this->assertTrue(Hash::check('5678', $updatedEmployee->pin_hash));
        $this->assertFalse(Hash::check('1234', $updatedEmployee->pin_hash));
        $this->assertStringNotContainsString('5678', $updatedEmployee->pin_hash);

        $this->actingAs($user)->patch(route('tenant.employees.state', $employee->id), [
            'is_active' => '1',
        ])->assertRedirect(route('tenant.employees.index'));

        $this->assertSame(1, (int) $tenant->table('employees')->where('id', $employee->id)->value('is_active'));

        $this->actingAs($user)->get(route('tenant.employees.edit', $employee->id))
            ->assertOk()
            ->assertDontSee('5678')
            ->assertDontSee('1234');
    }

    public function test_employee_list_filters_by_branch_and_employee_code_or_name(): void
    {
        $user = $this->createTenantUser();
        $firstBranchId = $this->createBranch('NORTE', 'Sucursal Norte');
        $secondBranchId = $this->createBranch('SUR', 'Sucursal Sur');
        $this->createEmployee($firstBranchId, 'E-0100', 'Lucía Sol');
        $this->createEmployee($firstBranchId, 'E-0101', 'Bruno Luna');
        $this->createEmployee($secondBranchId, 'E-0200', 'Ximena Mar');

        $this->actingAs($user)->get(route('tenant.employees.index', [
            'branch_id' => $firstBranchId,
            'q' => 'Luna',
        ]))->assertOk()
            ->assertSee('Bruno Luna')
            ->assertDontSee('Lucía Sol')
            ->assertDontSee('Ximena Mar');

        $this->get(route('tenant.employees.index', [
            'branch_id' => $firstBranchId,
            'q' => '0100',
        ]))->assertOk()
            ->assertSee('Lucía Sol')
            ->assertDontSee('Ximena Mar');
    }

    public function test_employee_creation_requires_a_branch_and_a_four_to_eight_digit_pin(): void
    {
        $user = $this->createTenantUser();

        $response = $this->actingAs($user)->post(route('tenant.employees.store'), [
            'employee_code' => 'E-0042',
            'name' => 'Ana Torres',
            'pin' => '123',
            'is_active' => '1',
        ]);
        $response->assertSessionHasErrors([
            'branch_id' => 'Selecciona una sucursal para el empleado.',
            'pin' => 'El PIN debe contener entre 4 y 8 dígitos.',
        ]);
        $response->assertSessionHas(
            '_old_input',
            fn (array $oldInput): bool => ! array_key_exists('pin', $oldInput),
        );

        $this->assertSame(0, DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('employees')->count());
    }

    public function test_employee_created_in_panel_records_branch_and_uses_its_timezone_for_kiosk_punch(): void
    {
        $user = $this->createTenantUser();

        $this->actingAs($user)->post(route('tenant.branches.store'), [
            'code' => 'TIJ',
            'name' => 'Sucursal Tijuana',
            'timezone' => 'America/Tijuana',
            'address' => '',
            'is_active' => '1',
        ])->assertRedirect();

        $branchId = (int) DB::connection(self::TENANT_FIXTURE_CONNECTION)
            ->table('branches')
            ->where('code', 'TIJ')
            ->value('id');

        $this->post(route('tenant.employees.store'), [
            'branch_id' => $branchId,
            'employee_code' => 'TIJ-001',
            'name' => 'Emilia Ríos',
            'pin' => '2468',
            'is_active' => '1',
        ])->assertRedirect();

        $this->travelTo(new \DateTimeImmutable('2026-12-19T18:30:00+00:00'));

        $this->postJson(route('tenant.clock.punches.store'), [
            'employee_code' => 'TIJ-001',
            'pin' => '2468',
            'client_event_id' => '71a3fbc0-3412-4e16-9e54-2f819a67a1d1',
        ])->assertCreated()
            ->assertJsonPath('punch.employee.name', 'Emilia Ríos')
            ->assertJsonPath('punch.punched_at_local', '2026-12-19 10:30:00')
            ->assertJsonPath('punch.timezone', 'America/Tijuana');

        $punch = DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('punches')->first();
        $employee = DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('employees')->first();
        $this->assertSame($branchId, (int) $punch->branch_id);
        $this->assertSame((int) $employee->id, (int) $punch->employee_id);
    }

    public function test_user_cannot_select_another_tenants_active_context(): void
    {
        $user = $this->createTenantUser();
        $otherUser = User::factory()->create();
        $otherTenantId = $this->assignTestTenantRole($otherUser);

        $this->actingAs($user)
            ->withSession(['active_tenant_id' => $otherTenantId])
            ->get(route('tenant.employees.index'))
            ->assertForbidden();
    }

    public function test_unauthenticated_users_are_redirected_from_branch_and_employee_modules(): void
    {
        $this->get(route('tenant.branches.index'))
            ->assertRedirect(route('login'));

        $this->get(route('tenant.employees.index'))
            ->assertRedirect(route('login'));
    }

    public function test_employee_role_cannot_access_workforce_management(): void
    {
        $employee = $this->createTenantUser('employee');

        $this->actingAs($employee)
            ->get(route('tenant.branches.index'))
            ->assertForbidden();
    }

    public function test_plan_limits_additions_of_branches_and_employees(): void
    {
        $user = $this->createTenantUser();
        $tenantId = (int) DB::table('tenant_users')->where('user_id', $user->id)->value('tenant_id');
        $planId = (int) DB::table('plans')->insertGetId([
            'code' => 'LIMITED',
            'name' => 'Plan limitado',
            'limits' => json_encode(['max_branches' => 1, 'max_employees' => 1]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenants')->where('id', $tenantId)->update(['plan_id' => $planId]);

        $this->actingAs($user)->post(route('tenant.branches.store'), [
            'code' => 'NORTE',
            'name' => 'Sucursal Norte',
            'timezone' => '',
            'address' => '',
            'is_active' => '1',
        ])->assertRedirect();

        $this->post(route('tenant.branches.store'), [
            'code' => 'SUR',
            'name' => 'Sucursal Sur',
            'timezone' => '',
            'address' => '',
            'is_active' => '1',
        ])->assertStatus(409);

        $branchId = (int) DB::connection(self::TENANT_FIXTURE_CONNECTION)
            ->table('branches')
            ->where('code', 'NORTE')
            ->value('id');
        $employeePayload = [
            'branch_id' => $branchId,
            'employee_code' => 'E-0001',
            'name' => 'Ana Torres',
            'pin' => '1234',
            'is_active' => '1',
        ];

        $this->post(route('tenant.employees.store'), $employeePayload)->assertRedirect();

        $this->post(route('tenant.employees.store'), [
            ...$employeePayload,
            'employee_code' => 'E-0002',
        ])->assertStatus(409);

        $this->assertSame(1, DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('branches')->count());
        $this->assertSame(1, DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('employees')->count());
    }

    public function test_workforce_migration_is_repeatable_without_mutating_existing_punches(): void
    {
        $branchId = $this->createBranch('NORTE', 'Sucursal Norte');
        $employeeId = $this->createEmployee($branchId, 'E-0001', 'Ana Torres');
        $tenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $punchId = (int) $tenant->table('punches')->insertGetId([
            'employee_id' => $employeeId,
            'branch_id' => $branchId,
            'punched_at' => '2026-12-19 09:00:00+00:00',
            'direction' => 'in',
            'source' => 'web',
            'deduplication_key' => 'existing-workforce-punch',
            'created_at' => '2026-12-19 09:00:00+00:00',
        ]);
        $originalPunch = (array) $tenant->table('punches')->where('id', $punchId)->first();
        Schema::connection(self::TENANT_FIXTURE_CONNECTION)->table('employees', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id')->nullable()->change();
        });
        $tenant->table('employees')->where('id', $employeeId)->update(['branch_id' => null]);

        $originalDefault = DB::getDefaultConnection();
        DB::setDefaultConnection(self::TENANT_FIXTURE_CONNECTION);

        try {
            $migration = require base_path('database/migrations/tenant/2026_12_19_063953_add_tenant_workforce_schema.php');
            $migration->up();
            $migration->up();
        } finally {
            DB::setDefaultConnection($originalDefault);
        }

        $tenantSchema = Schema::connection(self::TENANT_FIXTURE_CONNECTION);
        $this->assertTrue($tenantSchema->hasForeignKey('employees', ['branch_id']));
        $this->assertTrue($tenantSchema->hasForeignKey('punches', ['employee_id']));
        $this->assertTrue($tenantSchema->hasForeignKey('punches', ['branch_id']));
        $this->assertSame($originalPunch, (array) $tenant->table('punches')->where('id', $punchId)->first());
        $this->assertSame(
            (int) $tenant->table('branches')->where('code', 'SUC-LEGACY')->value('id'),
            (int) $tenant->table('employees')->where('id', $employeeId)->value('branch_id'),
        );
        $this->assertNotSame($branchId, (int) $tenant->table('employees')->where('id', $employeeId)->value('branch_id'));

        try {
            $tenant->table('punches')->where('id', $punchId)->update(['direction' => 'out']);
            $this->fail('Existing punches must remain immutable after the migration.');
        } catch (QueryException) {
            $this->assertSame($originalPunch, (array) $tenant->table('punches')->where('id', $punchId)->first());
        }
    }

    public function test_tenant_admin_manages_only_new_accounts_in_their_company(): void
    {
        $admin = $this->createTenantUser();
        $tenantId = (int) $admin->memberships()->value('tenant_id');
        $planId = DB::table('plans')->insertGetId([
            'code' => 'USERS', 'name' => 'Users', 'limits' => json_encode(['max_users' => 3]),
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tenants')->where('id', $tenantId)->update(['plan_id' => $planId]);
        $existing = User::factory()->create(['email' => 'existing@example.test']);
        $payload = [
            'name' => 'Nuevo Usuario', 'email' => 'new@example.test',
            'password' => 'Strong-Password-12345', 'password_confirmation' => 'Strong-Password-12345',
            'role' => 'manager',
        ];

        $this->actingAs($admin)->get(route('tenant.users.index'))->assertOk();
        $this->post(route('tenant.users.store'), [...$payload, 'email' => 'EXISTING@example.test'])->assertSessionHasErrors('email');
        $this->post(route('tenant.users.store'), [...$payload, 'role' => 'super_admin'])->assertSessionHasErrors('role');
        $this->post(route('tenant.users.store'), $payload)->assertRedirect(route('tenant.users.index'));

        $created = User::where('email', 'new@example.test')->firstOrFail();
        $this->assertDatabaseHas('tenant_users', ['tenant_id' => $tenantId, 'user_id' => $created->id, 'role' => 'manager']);
        $this->assertDatabaseMissing('tenant_users', ['tenant_id' => $tenantId, 'user_id' => $existing->id]);
        $this->patch(route('tenant.users.update', $created->id), ['role' => 'tenant_admin'])->assertRedirect();
        $this->delete(route('tenant.users.destroy', $admin->id))->assertRedirect();
        $this->assertDatabaseMissing('tenant_users', ['tenant_id' => $tenantId, 'user_id' => $admin->id]);
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_tenant_users_cannot_cross_companies_escalate_or_remove_the_last_admin(): void
    {
        $admin = $this->createTenantUser();
        $tenantId = (int) $admin->memberships()->value('tenant_id');
        $other = User::factory()->create();
        $otherTenantId = $this->assignTestTenantRole($other);
        $manager = User::factory()->create();
        DB::table('tenant_users')->insert([
            'tenant_id' => $tenantId, 'user_id' => $manager->id, 'role' => 'manager',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($admin)->delete(route('tenant.users.destroy', $other->id))->assertNotFound();
        $this->patch(route('tenant.users.update', $manager->id), ['role' => 'super_admin'])->assertSessionHasErrors('role');
        $this->patch(route('tenant.users.update', $admin->id), ['role' => 'manager'])->assertStatus(409);
        $this->delete(route('tenant.users.destroy', $admin->id))->assertStatus(409);
        $this->assertDatabaseHas('tenant_users', ['tenant_id' => $otherTenantId, 'user_id' => $other->id, 'role' => 'tenant_admin']);
        $this->actingAs($manager)->get(route('tenant.users.index'))->assertForbidden();
    }

    public function test_tenant_connection_is_restored_between_two_tenants_after_an_exception(): void
    {
        $admin = $this->createTenantUser();
        $tenantA = DB::table('tenant_databases')->where('tenant_id', $admin->memberships()->value('tenant_id'))->first();
        $other = User::factory()->create();
        $tenantBId = $this->assignTestTenantRole($other);
        $secondPath = tempnam(sys_get_temp_dir(), 'tenant-switch-');
        $this->assertNotFalse($secondPath);
        $tenantBIdRecord = DB::table('tenant_databases')->insertGetId([
            'tenant_id' => $tenantBId, 'database_name' => $secondPath, 'host' => '127.0.0.1',
            'port' => 5432, 'username' => 'sqlite', 'credential_secret_ref' => 'local-env:DB_PASSWORD',
            'sslmode' => 'prefer', 'schema_version' => '2026_12_20_155848_create_tenant_daily_attendance_caps_table',
            'operation_id' => '1c6b8ee4-937a-4da6-83d7-c903151b1f02', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $tenantB = DB::table('tenant_databases')->where('id', $tenantBIdRecord)->first();
        $original = config('database.connections.tenant');
        $manager = app(TenantConnectionManager::class);

        try {
            try {
                $manager->activate($tenantA);
                $this->assertSame($this->tenantDatabasePath, DB::connection('tenant')->getDatabaseName());
                try {
                    app(TenantConnectionManager::class)->activate($tenantB);
                    $this->fail('A nested tenant switch must be rejected.');
                } catch (\RuntimeException $exception) {
                    $this->assertStringContainsString('already active', $exception->getMessage());
                }
                $this->assertSame($this->tenantDatabasePath, DB::connection('tenant')->getDatabaseName());
                throw new \RuntimeException('Request failed.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Request failed.', $exception->getMessage());
            } finally {
                $manager->release();
            }

            $this->assertSame($original, config('database.connections.tenant'));
            $manager->activate($tenantB);
            $this->assertSame($secondPath, DB::connection('tenant')->getDatabaseName());
            $manager->release();
            $manager->release();
            $this->assertSame($original, config('database.connections.tenant'));
        } finally {
            $manager->release();
            unlink($secondPath);
        }
    }

    public function test_connection_manager_rechecks_registry_before_connecting(): void
    {
        $admin = $this->createTenantUser();
        $tenantId = (int) $admin->memberships()->value('tenant_id');
        $database = DB::table('tenant_databases')->where('tenant_id', $tenantId)->first();
        DB::table('tenant_databases')->where('tenant_id', $tenantId)->update(['operation_id' => null]);
        $original = config('database.connections.tenant');

        try {
            (new TenantConnectionManager)->activate($database);
            $this->fail('A stale registry snapshot must not activate a tenant connection.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame($original, config('database.connections.tenant'));
    }

    private function createTenantUser(string $role = 'tenant_admin'): User
    {
        $user = User::factory()->create();
        $tenantId = $this->assignTestTenantRole($user, $role);

        DB::table('tenant_databases')->insert([
            'tenant_id' => $tenantId,
            'database_name' => $this->tenantDatabasePath,
            'host' => '127.0.0.1',
            'port' => 5432,
            'username' => 'sqlite',
            'credential_secret_ref' => 'local-env:DB_PASSWORD',
            'sslmode' => 'prefer',
            'schema_version' => '2026_12_20_155848_create_tenant_daily_attendance_caps_table',
            'operation_id' => '1c6b8ee4-937a-4da6-83d7-c903151b1f02',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function createBranch(string $code, string $name, ?string $timezone = null): int
    {
        return (int) DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('branches')->insertGetId([
            'code' => $code,
            'name' => $name,
            'timezone' => $timezone,
            'address' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createEmployee(int $branchId, string $employeeCode, string $name): int
    {
        return (int) DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('employees')->insertGetId([
            'branch_id' => $branchId,
            'employee_code' => $employeeCode,
            'name' => $name,
            'pin_hash' => Hash::make('1234'),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function migrateTenantFixture(): void
    {
        config([
            'database.connections.'.self::TENANT_FIXTURE_CONNECTION => [
                'driver' => 'sqlite',
                'database' => $this->tenantDatabasePath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge(self::TENANT_FIXTURE_CONNECTION);

        $originalDefault = DB::getDefaultConnection();
        DB::setDefaultConnection(self::TENANT_FIXTURE_CONNECTION);

        try {
            $attendanceMigration = require base_path('database/migrations/2026_12_18_000000_create_labor_attendance_schema.php');
            $attendanceMigration->up();
            $kioskMigration = require base_path('database/migrations/tenant/2026_12_19_061553_add_kiosk_pin_ingestion_to_tenant_schema.php');
            $kioskMigration->up();
            $workforceMigration = require base_path('database/migrations/tenant/2026_12_19_063953_add_tenant_workforce_schema.php');
            $workforceMigration->up();
            $reportingMigration = require base_path('database/migrations/tenant/2026_12_20_152159_add_attendance_reporting_schema.php');
            $reportingMigration->up();
            $outboxMigration = require base_path('database/migrations/tenant/2026_12_20_154935_create_attendance_recalculation_requests_table.php');
            $outboxMigration->up();
            $capsMigration = require base_path('database/migrations/tenant/2026_12_20_155848_create_tenant_daily_attendance_caps_table.php');
            $capsMigration->up();
        } finally {
            DB::setDefaultConnection($originalDefault);
            DB::purge(self::TENANT_FIXTURE_CONNECTION);
        }
    }
}
