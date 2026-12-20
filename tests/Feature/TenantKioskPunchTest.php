<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AttendanceRecalculationOutbox;
use App\Services\WeeklyAttendanceCalculator;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Tests\TestCase;

class TenantKioskPunchTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_FIXTURE_CONNECTION = 'tenant_kiosk_fixture';

    private string $tenantDatabasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $migration = require base_path('database/migrations/central/2026_12_18_000001_create_control_plane_schema.php');
        $migration->up();
        (require base_path('database/migrations/central/2026_12_20_173506_add_operation_id_to_tenant_databases.php'))->up();

        $tenantDatabasePath = tempnam(sys_get_temp_dir(), 'tenant-kiosk-');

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

    public function test_valid_pin_creates_a_punch_and_returns_the_dashboard_local_time(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');
        $this->travelTo(new \DateTimeImmutable('2026-12-19T18:30:00+00:00'));

        $response = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload());

        $response->assertCreated()
            ->assertJsonPath('punch.employee.name', 'Ana Torres')
            ->assertJsonPath('punch.employee.employee_code', '0042')
            ->assertJsonPath('punch.direction', 'in')
            ->assertJsonPath('punch.direction_label', 'Entrada')
            ->assertJsonPath('punch.punched_at', '2026-12-19T18:30:00.000000+00:00')
            ->assertJsonPath('punch.punched_at_local', '2026-12-19 12:30:00')
            ->assertJsonPath('punch.timezone', 'America/Mexico_City');

        $punch = DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('punches')->first();
        $this->assertNotNull($punch);
        $this->assertSame((int) $user->id, (int) $punch->recorded_by_user_id);
        $this->assertSame('web_kiosk_pin', $punch->source_channel);
        $this->assertSame(1, DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('punches')->count());
        $this->assertNull(config('database.connections.tenant'));
        $this->assertFalse(array_key_exists('tenant', DB::getConnections()));
    }

    public function test_local_punch_time_uses_the_tenant_dashboard_timezone(): void
    {
        $user = $this->createTenantUser();
        $tenantId = DB::table('tenant_users')->where('user_id', $user->id)->value('tenant_id');
        DB::table('tenants')->where('id', $tenantId)->update(['timezone' => 'America/Tijuana']);
        $this->createEmployee('0042', 'Ana Torres', '1234');
        $this->travelTo(new \DateTimeImmutable('2026-12-19T18:30:00+00:00'));

        $this->actingAs($user)
            ->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('punch.punched_at_local', '2026-12-19 10:30:00')
            ->assertJsonPath('punch.timezone', 'America/Tijuana');
    }

    public function test_kiosk_falls_back_to_mexico_city_for_an_invalid_tenant_timezone(): void
    {
        $user = $this->createTenantUser();
        $tenantId = DB::table('tenant_users')->where('user_id', $user->id)->value('tenant_id');
        DB::table('tenants')->where('id', $tenantId)->update(['timezone' => 'Invalid/Timezone']);

        $this->actingAs($user)->get(route('tenant.clock'))
            ->assertOk()
            ->assertSee('data-timezone="America/Mexico_City"', false)
            ->assertSee('America/Mexico_City');
    }

    public function test_kiosk_clock_uses_server_time_and_the_tenant_dashboard_timezone(): void
    {
        $user = $this->createTenantUser();
        $tenantId = DB::table('tenant_users')->where('user_id', $user->id)->value('tenant_id');
        DB::table('tenants')->where('id', $tenantId)->update(['timezone' => 'America/Tijuana']);
        $this->travelTo(new \DateTimeImmutable('2026-12-19T18:30:00+00:00'));

        $this->actingAs($user)->get(route('tenant.clock'))
            ->assertOk()
            ->assertSee('data-server-time="1797705000000"', false)
            ->assertSee('data-timezone="America/Tijuana"', false)
            ->assertSee('Zona horaria: America/Tijuana')
            ->assertSee('timeZone: kiosk.dataset.timezone', false)
            ->assertSee('window.setInterval(updateClock, 1000)', false);
    }

    public function test_kiosk_exposes_employee_code_pin_and_numeric_keypad_controls(): void
    {
        $user = $this->createTenantUser();

        $response = $this->actingAs($user)->get(route('tenant.clock'));

        $response->assertOk()
            ->assertSee('name="employee_code"', false)
            ->assertSee('name="pin"', false)
            ->assertSee('type="password"', false)
            ->assertSee('data-action="erase"', false)
            ->assertSee('Borrar')
            ->assertSee('data-action="clear"', false)
            ->assertSee('Limpiar');

        foreach (range(0, 9) as $digit) {
            $response->assertSee('data-key="'.$digit.'"', false);
        }
    }

    public function test_invalid_pin_returns_a_uniform_credential_error_without_a_punch(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');

        $response = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), [
            ...$this->validPayload(),
            'pin' => '9999',
        ]);

        $response->assertUnprocessable()->assertExactJson([
            'message' => 'Número de empleado o PIN inválido.',
        ]);
        $this->assertSame(0, DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('punches')->count());
    }

    public function test_invalid_client_event_id_is_rejected_without_a_punch(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');

        $response = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), [
            ...$this->validPayload(),
            'client_event_id' => 'not-a-uuid',
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('errors.client_event_id.0', 'No se pudo identificar la checada. Inténtalo de nuevo.');
        $this->assertSame(0, DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('punches')->count());
    }

    public function test_inactive_employee_receives_the_same_credential_error(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234', false);

        $response = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload());

        $response->assertUnprocessable()->assertExactJson([
            'message' => 'Número de empleado o PIN inválido.',
        ]);
        $this->assertSame(0, DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('punches')->count());
    }

    public function test_repeated_client_event_id_returns_the_original_punch_without_mutating_it(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');

        $this->actingAs($user)
            ->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertCreated();

        $tenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $originalPunch = (array) $tenant->table('punches')->first();

        $response = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload());

        $response->assertOk()
            ->assertJsonPath('punch.idempotent', true);
        $this->assertSame(1, $tenant->table('punches')->count());
        $this->assertSame($originalPunch, (array) $tenant->table('punches')->first());
        $this->assertSame('completed', $tenant->table('attendance_recalculation_requests')->value('status'));
        $this->assertSame(1, $tenant->table('attendance_recalculation_requests')->value('attempts'));
    }

    public function test_failed_calculation_preserves_punch_and_idempotent_retry_completes_it(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');
        $this->mock(WeeklyAttendanceCalculator::class, function (MockInterface $mock): void {
            $mock->shouldReceive('recalculateForPunch')->once()->andReturnUsing(function (Connection $connection, int $employeeId): void {
                $connection->table('attendance_days')->insert([
                    'employee_id' => $employeeId,
                    'work_date' => '2026-12-19',
                    'timezone' => 'America/Mexico_City',
                    'status' => 'incomplete',
                ]);
                throw new \RuntimeException('Calculation failed after a partial write');
            });
        });

        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('recalculation.status', 'failed')
            ->assertJsonPath('recalculation.error_code', 'calculation_failed')
            ->assertJsonPath('message', 'Checada registrada. El cálculo de asistencia requiere revisión.');

        $tenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $original = (array) $tenant->table('punches')->sole();
        $request = $tenant->table('attendance_recalculation_requests')->sole();
        $this->assertSame(0, $tenant->table('attendance_days')->count());
        $this->assertSame('failed', $request->status);
        $this->assertSame(1, $request->attempts);
        $this->assertSame(\RuntimeException::class, $request->last_error_class);
        $this->app->forgetInstance(WeeklyAttendanceCalculator::class);

        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertOk()
            ->assertJsonPath('punch.idempotent', true)
            ->assertJsonPath('recalculation.status', 'completed')
            ->assertJsonPath('recalculation.error_code', null);

        $this->assertSame($original, (array) $tenant->table('punches')->sole());
        $this->assertSame(2, $tenant->table('attendance_recalculation_requests')->value('attempts'));
        $this->assertSame(1, $tenant->table('attendance_recalculation_requests')->count());
    }

    public function test_contract_mode_keeps_punch_when_shift_is_missing(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');
        $tenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $tenant->table('tenant_attendance_settings')->where('id', 1)->update(['overtime_mode' => 'contract_shift']);

        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('recalculation.status', 'completed')
            ->assertJsonPath('recalculation.error_code', null);
        $this->assertSame(1, $tenant->table('punches')->count());
        $day = $tenant->table('attendance_days')->sole();
        $this->assertFalse((bool) $day->is_payroll_ready);
        $this->assertContains('missing_shift', json_decode($day->incidents, true)['codes']);
    }

    public function test_pending_request_survives_failure_to_record_calculation_status(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');
        $tenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $tenant->statement("CREATE TRIGGER fail_recalculation_update BEFORE UPDATE ON attendance_recalculation_requests BEGIN SELECT RAISE(ABORT, 'outbox unavailable'); END");

        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('recalculation.status', 'unknown')
            ->assertJsonPath('recalculation.error_code', 'recalculation_status_unavailable');
        $this->assertSame(1, $tenant->table('punches')->count());
        $this->assertSame('pending', $tenant->table('attendance_recalculation_requests')->value('status'));
        $this->assertSame(0, $tenant->table('attendance_days')->count());

        $tenant->statement('DROP TRIGGER fail_recalculation_update');
        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertOk()
            ->assertJsonPath('punch.idempotent', true)
            ->assertJsonPath('recalculation.status', 'completed');
        $this->assertSame(1, $tenant->table('punches')->count());
    }

    public function test_recovery_command_retries_only_an_active_tenant(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');
        $this->mock(WeeklyAttendanceCalculator::class, function (MockInterface $mock): void {
            $mock->shouldReceive('recalculateForPunch')->once()->andThrow(new \RuntimeException('Calculation failed'));
        });
        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertCreated()->assertJsonPath('recalculation.status', 'failed');
        $this->app->forgetInstance(WeeklyAttendanceCalculator::class);
        $tenantId = DB::table('tenant_users')->where('user_id', $user->id)->value('tenant_id');
        $tenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        DB::table('tenants')->where('id', $tenantId)->update(['status' => 'suspended']);

        $this->artisan('attendance:retry-recalculations', ['tenant_id' => $tenantId])->assertExitCode(1);
        $this->assertSame('failed', $tenant->table('attendance_recalculation_requests')->value('status'));
        $this->assertSame(1, $tenant->table('attendance_recalculation_requests')->value('attempts'));

        DB::table('tenants')->where('id', $tenantId)->update(['status' => 'active']);
        $this->artisan('attendance:retry-recalculations', ['tenant_id' => $tenantId])->assertExitCode(0);
        $this->assertSame('completed', $tenant->table('attendance_recalculation_requests')->value('status'));
        $this->assertSame(2, $tenant->table('attendance_recalculation_requests')->value('attempts'));
        $this->assertNull(config('database.connections.tenant'));
    }

    public function test_outbox_processing_is_isolated_to_the_explicit_tenant_connection(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');
        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload())->assertCreated();
        $firstTenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $this->assertSame('completed', $firstTenant->table('attendance_recalculation_requests')->value('status'));
        config(['database.connections.other_tenant' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $other = DB::connection('other_tenant');
        $other->getSchemaBuilder()->create('employees', fn (Blueprint $table) => $table->id());
        $other->getSchemaBuilder()->create('punches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
        });
        $other->getSchemaBuilder()->create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->boolean('is_locked')->default(false);
        });
        $originalDefault = DB::getDefaultConnection();
        DB::setDefaultConnection('other_tenant');
        try {
            (require base_path('database/migrations/tenant/2026_12_20_154935_create_attendance_recalculation_requests_table.php'))->up();
        } finally {
            DB::setDefaultConnection($originalDefault);
        }
        $other->table('employees')->insert(['id' => 1]);
        $other->table('punches')->insert(['id' => 1, 'employee_id' => 1]);
        $this->mock(WeeklyAttendanceCalculator::class, function (MockInterface $mock): void {
            $mock->shouldReceive('recalculateForPunch')->once()->andThrow(new \RuntimeException('Other tenant failure'));
        });
        $outbox = app(AttendanceRecalculationOutbox::class);
        $other->transaction(fn () => $outbox->enqueue($other, 1, 1));

        $result = $outbox->process($other, 1, 1);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('failed', $other->table('attendance_recalculation_requests')->value('status'));
        $this->assertSame('completed', $firstTenant->table('attendance_recalculation_requests')->value('status'));
        DB::purge('other_tenant');
    }

    public function test_ambiguous_historic_adjustment_does_not_discard_kiosk_punch(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');

        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('recalculation.status', 'failed')
            ->assertJsonPath('recalculation.error_code', 'legacy_adjustment_ambiguous');

        $tenant = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $this->assertSame(1, $tenant->table('punches')->count());
        $this->assertSame('legacy_adjustment_ambiguous', $tenant->table('attendance_recalculation_requests')->value('last_error_code'));
    }

    public function test_new_event_id_alternates_the_employee_mark_to_exit(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');

        $this->actingAs($user)
            ->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('punch.direction', 'in');

        $response = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), [
            ...$this->validPayload(),
            'client_event_id' => '0ccaece0-270a-4f91-a726-7de52a98a2c3',
        ]);

        $response->assertCreated()
            ->assertJsonPath('punch.direction', 'out')
            ->assertJsonPath('punch.direction_label', 'Salida');
    }

    public function test_kiosk_recalculates_overnight_entry_week_in_the_tenant_transaction(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');
        $this->travelTo(new \DateTimeImmutable('2026-12-21T05:00:00+00:00'));

        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $this->validPayload())->assertCreated();
        $this->travelTo(new \DateTimeImmutable('2026-12-21T13:00:00+00:00'));
        $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), [
            ...$this->validPayload(),
            'client_event_id' => '0ccaece0-270a-4f91-a726-7de52a98a2c3',
        ])->assertCreated();

        $days = DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('attendance_days')->get();
        $this->assertCount(1, $days);
        $this->assertSame('2026-12-20', $days[0]->work_date);
        $this->assertSame(480, $days[0]->worked_minutes);
        $this->assertFalse((bool) $days[0]->is_payroll_ready);
    }

    public function test_tenant_migration_adds_a_missing_pin_hash_column_idempotently(): void
    {
        Schema::connection(self::TENANT_FIXTURE_CONNECTION)->table('employees', function (Blueprint $table): void {
            $table->dropColumn('pin_hash');
        });

        $originalDefault = DB::getDefaultConnection();
        DB::setDefaultConnection(self::TENANT_FIXTURE_CONNECTION);

        try {
            $migration = require base_path('database/migrations/tenant/2026_12_19_061553_add_kiosk_pin_ingestion_to_tenant_schema.php');
            $migration->up();
            $migration->up();
        } finally {
            DB::setDefaultConnection($originalDefault);
        }

        $this->assertTrue(Schema::connection(self::TENANT_FIXTURE_CONNECTION)->hasColumn('employees', 'pin_hash'));
    }

    public function test_pin_endpoint_is_rate_limited_per_tenant_ip_and_employee_code(): void
    {
        $user = $this->createTenantUser();
        $this->createEmployee('0042', 'Ana Torres', '1234');
        $payload = [
            ...$this->validPayload(),
            'pin' => '9999',
        ];

        $response = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $payload);
        $response->assertUnprocessable();

        for ($attempt = 1; $attempt < 5; $attempt++) {
            $response = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $payload);
        }

        $response->assertUnprocessable();
        $response = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), $payload);
        $response->assertTooManyRequests();

        $otherEmployeeResponse = $this->actingAs($user)->postJson(route('tenant.clock.punches.store'), [
            ...$payload,
            'employee_code' => '0099',
        ]);
        $otherEmployeeResponse->assertUnprocessable();
        $this->assertSame(0, DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('punches')->count());
    }

    public function test_tenant_admin_dashboard_links_to_the_operational_kiosk(): void
    {
        $user = $this->createTenantUser();

        $this->actingAs($user)->get(route('tenant.dashboard'))
            ->assertOk()
            ->assertSee(route('tenant.clock'), false)
            ->assertSee('Abrir reloj checador por PIN');

        $this->get(route('tenant.clock'))
            ->assertOk()
            ->assertSee('Número de empleado')
            ->assertSee('Registrar checada')
            ->assertSee('Borrar')
            ->assertSee('Limpiar');
    }

    public function test_authorized_manager_can_open_the_tenant_kiosk(): void
    {
        $manager = $this->createTenantUser('manager');

        $this->actingAs($manager)->get(route('tenant.clock'))->assertOk();
    }

    public function test_employee_role_cannot_use_the_admin_kiosk_endpoint(): void
    {
        $employee = $this->createTenantUser('employee');

        $this->actingAs($employee)
            ->postJson(route('tenant.clock.punches.store'), $this->validPayload())
            ->assertForbidden();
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

    private function createEmployee(string $employeeCode, string $name, string $pin, bool $isActive = true): void
    {
        $branchId = DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('branches')->value('id')
            ?? $this->createBranch();

        DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('employees')->insert([
            'branch_id' => $branchId,
            'employee_code' => $employeeCode,
            'name' => $name,
            'pin_hash' => Hash::make($pin),
            'is_active' => $isActive,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function validPayload(): array
    {
        return [
            'employee_code' => '0042',
            'pin' => '1234',
            'client_event_id' => '0ccaece0-270a-4f91-a726-7de52a98a2c2',
        ];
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
            if ($this->name() === 'test_ambiguous_historic_adjustment_does_not_discard_kiosk_punch') {
                DB::table('attendance_adjustments')->insert([
                    'employee_id' => 1,
                    'adjusted_by_user_id' => 1,
                    'new_punched_at' => '2026-12-19 10:00:00+00:00',
                    'reason' => 'Legacy adjustment',
                ]);
            }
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

    private function createBranch(): int
    {
        return (int) DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('branches')->insertGetId([
            'code' => 'TEST',
            'name' => 'Sucursal de prueba',
            'timezone' => null,
            'address' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
