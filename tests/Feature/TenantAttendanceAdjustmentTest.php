<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WeeklyAttendanceCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantAttendanceAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'adjustment_fixture';

    private string $tenantDatabasePath;

    protected function setUp(): void
    {
        parent::setUp();

        (require database_path('migrations/central/2026_12_18_000001_create_control_plane_schema.php'))->up();
        (require database_path('migrations/central/2026_12_20_152124_add_locked_attendance_reopen_permissions.php'))->up();
        (require database_path('migrations/central/2026_12_20_173506_add_operation_id_to_tenant_databases.php'))->up();
        $path = tempnam(sys_get_temp_dir(), 'tenant-adjustment-');
        if ($path === false) {
            throw new \RuntimeException('Could not create the tenant database fixture.');
        }
        $this->tenantDatabasePath = $path;
        config(['database.connections.'.self::FIXTURE => [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::FIXTURE);
        try {
            foreach ([
                '2026_12_18_000000_create_labor_attendance_schema.php',
                'tenant/2026_12_19_061553_add_kiosk_pin_ingestion_to_tenant_schema.php',
                'tenant/2026_12_19_063953_add_tenant_workforce_schema.php',
                'tenant/2026_12_20_152159_add_attendance_reporting_schema.php',
                'tenant/2026_12_20_154935_create_attendance_recalculation_requests_table.php',
                'tenant/2026_12_20_155848_create_tenant_daily_attendance_caps_table.php',
            ] as $migration) {
                (require database_path('migrations/'.$migration))->up();
            }
        } finally {
            DB::setDefaultConnection($original);
        }
        config([
            'database.connections.pgsql.driver' => 'sqlite',
            'database.connections.pgsql.database' => $path,
            'database.connections.pgsql.url' => null,
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge(self::FIXTURE);
        unlink($this->tenantDatabasePath);
        parent::tearDown();
    }

    public function test_daily_adjustments_accumulate_and_keep_punches_unchanged(): void
    {
        $user = $this->tenantUser();
        $employeeId = $this->employeeWithDay();
        $original = DB::connection(self::FIXTURE)->table('punches')->orderBy('id')->get()
            ->map(fn (object $punch): array => (array) $punch)->all();
        $payload = ['employee_id' => $employeeId, 'work_date' => '2026-12-14', 'reason' => 'Corrección autorizada'];

        $this->actingAs($user)->postJson(route('tenant.attendance.adjustments.store'), [
            ...$payload, 'delta_minutes' => 15,
        ])->assertCreated();
        $this->postJson(route('tenant.attendance.adjustments.store'), [
            ...$payload, 'delta_minutes' => -5,
        ])->assertCreated();

        $tenant = DB::connection(self::FIXTURE);
        $this->assertSame(490, $tenant->table('attendance_days')->where('employee_id', $employeeId)->value('worked_minutes'));
        $this->assertSame(2, $tenant->table('attendance_adjustments')->count());
        $this->assertSame($original, $tenant->table('punches')->orderBy('id')->get()
            ->map(fn (object $punch): array => (array) $punch)->all());
        $this->assertSame($user->id, $tenant->table('attendance_adjustments')->orderBy('id')->value('adjusted_by_user_id'));
    }

    public function test_locked_day_requires_explicit_tenant_permission_and_audits_reopening(): void
    {
        $user = $this->tenantUser();
        $employeeId = $this->employeeWithDay();
        $tenant = DB::connection(self::FIXTURE);
        $tenant->table('attendance_days')->where('employee_id', $employeeId)->update(['is_locked' => true]);
        $payload = [
            'employee_id' => $employeeId, 'work_date' => '2026-12-14',
            'delta_minutes' => 30, 'reason' => 'Corrección de cierre',
        ];

        $this->actingAs($user)->postJson(route('tenant.attendance.adjustments.store'), $payload)->assertStatus(409);
        $this->postJson(route('tenant.attendance.adjustments.store'), [...$payload, 'reopen_locked' => true])->assertForbidden();
        $this->assertSame(0, $tenant->table('attendance_adjustments')->count());
        $this->assertTrue((bool) $tenant->table('attendance_days')->where('employee_id', $employeeId)->value('is_locked'));

        DB::table('tenant_users')->where('user_id', $user->id)->update(['can_reopen_locked_days' => true]);
        $this->postJson(route('tenant.attendance.adjustments.store'), [...$payload, 'reopen_locked' => true])->assertCreated();

        $day = $tenant->table('attendance_days')->where('employee_id', $employeeId)->first();
        $adjustment = $tenant->table('attendance_adjustments')->first();
        $this->assertFalse((bool) $day->is_locked);
        $this->assertTrue((bool) $day->requires_recalc);
        $this->assertSame(510, $day->worked_minutes);
        $this->assertTrue((bool) $adjustment->reopened_from_lock);
        $this->assertSame($user->id, $adjustment->adjusted_by_user_id);
        $this->assertSame('Corrección de cierre', $adjustment->reason);
    }

    public function test_punch_correction_replaces_only_the_explicit_adjustment(): void
    {
        $user = $this->tenantUser();
        $employeeId = $this->employeeWithDay();
        $tenant = DB::connection(self::FIXTURE);
        $punch = $tenant->table('punches')->where('direction', 'out')->first();
        $payload = [
            'employee_id' => $employeeId,
            'punch_id' => $punch->id,
            'new_punched_at' => '2026-12-14T23:30:00Z',
            'reason' => 'Primera corrección',
        ];
        $firstId = $this->actingAs($user)->postJson(route('tenant.attendance.adjustments.store'), $payload)
            ->assertCreated()->json('id');

        $this->postJson(route('tenant.attendance.adjustments.store'), [
            ...$payload, 'new_punched_at' => '2026-12-14T23:10:00Z',
            'reason' => 'Corrección revisada', 'supersedes_adjustment_id' => $firstId,
        ])->assertCreated();

        $this->assertSame(490, $tenant->table('attendance_days')->where('employee_id', $employeeId)->value('worked_minutes'));
        $this->assertSame($punch->punched_at, $tenant->table('punches')->where('id', $punch->id)->value('punched_at'));
        $this->assertSame(2, $tenant->table('attendance_adjustments')->count());
        $this->postJson(route('tenant.attendance.adjustments.store'), [
            ...$payload, 'supersedes_adjustment_id' => $firstId,
        ])->assertUnprocessable()->assertJsonValidationErrors('supersedes_adjustment_id');
    }

    public function test_reopening_cannot_be_claimed_for_an_unlocked_day(): void
    {
        $user = $this->tenantUser();
        $employeeId = $this->employeeWithDay();
        DB::table('tenant_users')->where('user_id', $user->id)->update(['can_reopen_locked_days' => true]);

        $this->actingAs($user)->postJson(route('tenant.attendance.adjustments.store'), [
            'employee_id' => $employeeId, 'work_date' => '2026-12-14', 'delta_minutes' => 5,
            'reason' => 'Corrección', 'reopen_locked' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('reopen_locked');

        $this->assertSame(0, DB::connection(self::FIXTURE)->table('attendance_adjustments')->count());
    }

    public function test_adjustments_reject_other_employees_punch_and_employee_role(): void
    {
        $user = $this->tenantUser();
        $employeeId = $this->employeeWithDay();
        $otherId = DB::connection(self::FIXTURE)->table('employees')->insertGetId([
            'employee_code' => 'E2', 'name' => 'Otro', 'branch_id' => 1,
        ]);
        $punchId = DB::connection(self::FIXTURE)->table('punches')->where('employee_id', $employeeId)->value('id');
        $payload = [
            'employee_id' => $otherId, 'punch_id' => $punchId,
            'new_punched_at' => '2026-12-14T15:05:00Z', 'reason' => 'Corrección',
        ];

        $this->actingAs($user)->postJson(route('tenant.attendance.adjustments.store'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('punch_id');
        DB::table('tenant_users')->where('user_id', $user->id)->update(['role' => 'employee']);
        $this->postJson(route('tenant.attendance.adjustments.store'), $payload)->assertForbidden();
        $this->assertSame(0, DB::connection(self::FIXTURE)->table('attendance_adjustments')->count());
    }

    public function test_manager_receives_403_when_creating_attendance_adjustment(): void
    {
        $user = $this->tenantUser('manager');
        $employeeId = $this->employeeWithDay();

        $this->actingAs($user)->postJson(route('tenant.attendance.adjustments.store'), [
            'employee_id' => $employeeId,
            'work_date' => '2026-12-14',
            'delta_minutes' => 10,
            'reason' => 'Corrección de asistencia',
        ])->assertForbidden();

        $this->assertSame(0, DB::connection(self::FIXTURE)->table('attendance_adjustments')->count());
    }

    public function test_adjustments_reject_mixed_types_and_timestamps_without_timezone(): void
    {
        $user = $this->tenantUser();
        $employeeId = $this->employeeWithDay();
        $punchId = DB::connection(self::FIXTURE)->table('punches')->value('id');
        $payload = [
            'employee_id' => $employeeId, 'punch_id' => $punchId,
            'new_punched_at' => '2026-12-14T15:05:00Z', 'reason' => 'Corrección',
        ];

        $this->actingAs($user)->postJson(route('tenant.attendance.adjustments.store'), [
            ...$payload, 'work_date' => '2026-12-14', 'delta_minutes' => 10,
        ])->assertUnprocessable()->assertJsonValidationErrors('punch_id');
        $this->postJson(route('tenant.attendance.adjustments.store'), [
            ...$payload, 'new_punched_at' => '2026-12-14T15:05:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('new_punched_at');

        $this->assertSame(0, DB::connection(self::FIXTURE)->table('attendance_adjustments')->count());
    }

    public function test_adjustments_cannot_use_another_tenant_context(): void
    {
        $user = $this->tenantUser();
        $employeeId = $this->employeeWithDay();
        $otherTenant = $this->assignTestTenantRole(User::factory()->create());

        $this->actingAs($user)->withSession(['active_tenant_id' => $otherTenant])
            ->postJson(route('tenant.attendance.adjustments.store'), [
                'employee_id' => $employeeId, 'work_date' => '2026-12-14',
                'delta_minutes' => 10, 'reason' => 'Corrección',
            ])->assertForbidden();

        $this->assertSame(0, DB::connection(self::FIXTURE)->table('attendance_adjustments')->count());
    }

    private function tenantUser(string $role = 'tenant_admin'): User
    {
        $user = User::factory()->create();
        $tenantId = $this->assignTestTenantRole($user, $role);
        DB::table('tenant_databases')->insert([
            'tenant_id' => $tenantId, 'database_name' => $this->tenantDatabasePath,
            'host' => '127.0.0.1', 'port' => 5432, 'username' => 'sqlite',
            'credential_secret_ref' => 'local-env:DB_PASSWORD', 'sslmode' => 'prefer',
            'schema_version' => '2026_12_20_155848_create_tenant_daily_attendance_caps_table',
            'operation_id' => '1c6b8ee4-937a-4da6-83d7-c903151b1f02',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    private function employeeWithDay(): int
    {
        $tenant = DB::connection(self::FIXTURE);
        $branchId = $tenant->table('branches')->insertGetId(['code' => 'B1', 'name' => 'Matriz']);
        $shiftId = $tenant->table('shifts')->insertGetId([
            'name' => 'Día', 'type' => 'diurna', 'start_time' => '09:00:00', 'end_time' => '17:00:00',
        ]);
        $employeeId = (int) $tenant->table('employees')->insertGetId([
            'employee_code' => 'E1', 'name' => 'Empleado', 'branch_id' => $branchId, 'default_shift_id' => $shiftId,
        ]);
        $tenant->table('labor_law_policies')->insert([
            'code' => 'TEST', 'name' => 'Prueba', 'effective_from' => '2026-01-01',
            'max_weekly_hours' => 48, 'max_daily_diurnal_hours' => 8, 'max_daily_nocturnal_hours' => 7,
            'max_daily_mixed_hours' => 7.5, 'mandatory_rest_days_per_week' => 1,
            'max_overtime_hours_per_day' => 3, 'max_overtime_days_per_week' => 3,
            'max_overtime_double_hours_per_week' => 9, 'is_active' => true,
        ]);
        foreach (['in' => '2026-12-14 15:00:00+00:00', 'out' => '2026-12-14 23:00:00+00:00'] as $direction => $at) {
            $tenant->table('punches')->insert([
                'employee_id' => $employeeId, 'branch_id' => $branchId, 'direction' => $direction,
                'punched_at' => $at, 'source' => 'web', 'deduplication_key' => 'fixture-'.$direction,
            ]);
        }
        app(WeeklyAttendanceCalculator::class)->recalculateWeeks($tenant, $employeeId, ['2026-12-14']);

        return $employeeId;
    }
}
