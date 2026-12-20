<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PDO;
use PDOException;
use Tests\TestCase;

class AttendanceReportingMigrationTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = DB::getDefaultConnection();
        config(['database.connections.attendance_migration_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('attendance_migration_test');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->originalConnection);
        DB::purge('attendance_migration_test');

        parent::tearDown();
    }

    public function test_migration_preserves_historical_data_and_does_not_consolidate_it(): void
    {
        $this->migrateLegacySchema();
        $policyId = $this->createPolicy();
        $branchId = DB::table('branches')->insertGetId(['code' => 'LEGACY', 'name' => 'Legacy']);
        DB::table('employees')->insert([
            'id' => 10,
            'branch_id' => $branchId,
            'employee_code' => 'LEGACY-10',
            'name' => 'Legacy employee',
        ]);
        $punchId = DB::table('punches')->insertGetId([
            'employee_id' => 10,
            'punched_at' => '2026-12-19 08:00:00',
            'direction' => 'in',
            'source' => 'web',
            'deduplication_key' => 'legacy-punch',
        ]);
        DB::table('attendance_days')->insert([
            'id' => 1,
            'employee_id' => 10,
            'work_date' => '2026-12-19',
            'policy_id' => $policyId,
            'timezone' => 'America/Mexico_City',
            'worked_minutes' => 480,
            'status' => 'present',
        ]);
        DB::table('attendance_adjustments')->insert([
            'id' => 1,
            'employee_id' => 10,
            'adjusted_by_user_id' => 20,
            'punch_id' => $punchId,
            'new_punched_at' => '2026-12-19 09:00:00',
            'reason' => 'Legacy correction',
        ]);
        DB::table('attendance_adjustments')->insert([
            'id' => 2,
            'employee_id' => 10,
            'adjusted_by_user_id' => 20,
            'new_punched_at' => '2026-12-19 10:00:00',
            'reason' => 'Unlinked legacy correction',
        ]);
        $punchTriggers = DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = 'punches' ORDER BY name");

        $migration = $this->migration();
        $migration->up();

        $this->assertCount(2, $punchTriggers);
        $this->assertSame(json_encode($punchTriggers), json_encode(DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = 'punches' ORDER BY name")));
        $this->assertNull(DB::table('attendance_adjustments')->where('id', 2)->value('punch_id'));
        $this->assertSame('Unlinked legacy correction', DB::table('attendance_adjustments')->where('id', 2)->value('reason'));
        $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->where('id', 2)->update(['reason' => 'Modified legacy']));
        $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->where('id', 2)->delete());

        $day = DB::table('attendance_days')->where('id', 1)->first();
        $this->assertSame(480, $day->worked_minutes);
        $this->assertSame($policyId, $day->policy_id);
        $this->assertSame(0, $day->is_payroll_ready);
        $this->assertSame(1, $day->requires_recalc);
        $this->assertNull($day->branch_id);
        $this->assertNull($day->iso_year);
        $this->assertNull($day->iso_week);
        $this->assertNull($day->weekly_cap_minutes);
        $this->assertNull($day->base_minutes);
        $this->assertNull($day->above_shift_minutes);
        $this->assertNull($day->remainder_microseconds);
        $this->assertNull($day->incidents);
        $this->assertSame(0, $day->overtime_double_minutes);
        $this->assertSame(0, $day->overtime_triple_minutes);
        $legacyAdjustment = DB::table('attendance_adjustments')->where('id', 1)->first();
        $this->assertSame(20, $legacyAdjustment->adjusted_by_user_id);
        $this->assertSame($punchId, $legacyAdjustment->punch_id);
        $this->assertSame('Legacy correction', $legacyAdjustment->reason);
        $this->assertNull($legacyAdjustment->work_date);
        $this->assertNull($legacyAdjustment->delta_minutes);
        $this->assertSame(0, $legacyAdjustment->reopened_from_lock);

        DB::table('attendance_days')->where('id', 1)->update([
            'policy_id' => null,
            'is_payroll_ready' => true,
            'requires_recalc' => false,
            'iso_year' => 2026,
            'iso_week' => 51,
            'weekly_cap_minutes' => 2880,
            'base_minutes' => 450,
            'above_shift_minutes' => 30,
            'remainder_microseconds' => 59999999,
            'incidents' => json_encode(['missing_exit']),
        ]);
        $migration->up();
        $this->assertSame(json_encode($punchTriggers), json_encode(DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = 'punches' ORDER BY name")));

        $day = DB::table('attendance_days')->where('id', 1)->first();
        $this->assertNull($day->policy_id);
        $this->assertSame('present', $day->status);
        $this->assertSame(1, $day->is_payroll_ready);
        $this->assertSame(0, $day->requires_recalc);
        $this->assertSame(['missing_exit'], json_decode($day->incidents, true));
        $this->assertSame(30, $day->above_shift_minutes);
        $this->assertSame(59999999, $day->remainder_microseconds);
        $this->assertTrue(Schema::hasIndex('attendance_days', 'attendance_days_employee_date_unique'));
        $this->assertTrue(Schema::hasIndex('attendance_days', 'attendance_days_date_status_idx'));
        $this->assertTrue(Schema::hasForeignKey('attendance_days', ['policy_id']));
        $this->assertQueryFails(fn () => DB::table('attendance_days')->where('id', 1)->update(['policy_id' => 999]));
        $this->assertQueryFails(fn () => DB::table('attendance_days')->insert([
            'employee_id' => 10,
            'work_date' => '2026-12-19',
            'timezone' => 'America/Mexico_City',
            'status' => 'incomplete',
        ]));
    }

    public function test_daily_and_punch_adjustments_remain_distinct_and_references_are_valid(): void
    {
        $this->migrateLegacySchema();
        $this->migration()->up();

        $branchId = DB::table('branches')->insertGetId(['code' => 'NORTH', 'name' => 'North']);
        $employeeId = DB::table('employees')->insertGetId([
            'branch_id' => $branchId,
            'employee_code' => 'EMP-1',
            'name' => 'Employee',
        ]);
        $punchId = DB::table('punches')->insertGetId([
            'employee_id' => $employeeId,
            'punched_at' => '2026-12-19 08:00:00',
            'direction' => 'in',
            'source' => 'web',
            'deduplication_key' => 'punch-1',
        ]);
        DB::table('attendance_adjustments')->insert([
            'employee_id' => $employeeId,
            'adjusted_by_user_id' => 20,
            'punch_id' => $punchId,
            'new_punched_at' => '2026-12-19 08:10:00',
            'reason' => 'Punch correction',
        ]);
        $firstId = DB::table('attendance_adjustments')->insertGetId([
            'employee_id' => $employeeId,
            'adjusted_by_user_id' => 20,
            'work_date' => '2026-12-19',
            'delta_minutes' => -30,
            'reason' => 'Daily correction',
            'reopened_from_lock' => true,
        ]);
        $secondId = DB::table('attendance_adjustments')->insertGetId([
            'employee_id' => $employeeId,
            'adjusted_by_user_id' => 21,
            'work_date' => '2026-12-19',
            'delta_minutes' => 15,
            'supersedes_adjustment_id' => $firstId,
            'reason' => 'Revised correction',
        ]);
        $this->assertSame(-30, DB::table('attendance_adjustments')->where('id', $firstId)->value('delta_minutes'));
        $this->assertSame($firstId, DB::table('attendance_adjustments')->where('id', $secondId)->value('supersedes_adjustment_id'));

        $base = ['employee_id' => $employeeId, 'adjusted_by_user_id' => 20, 'reason' => 'Invalid'];
        foreach ([
            ['work_date' => '2026-12-19'],
            ['delta_minutes' => -1],
            ['work_date' => '2026-12-19', 'delta_minutes' => 1, 'new_punched_at' => '2026-12-19 09:00:00'],
            ['work_date' => '2026-12-19', 'delta_minutes' => 1, 'original_punched_at' => '2026-12-19 08:00:00'],
            ['work_date' => '2026-12-19', 'delta_minutes' => 1, 'punch_id' => $punchId],
            ['punch_id' => $punchId, 'new_punched_at' => '2026-12-19 09:00:00', 'supersedes_adjustment_id' => 999],
            ['id' => 1000, 'work_date' => '2026-12-19', 'delta_minutes' => 1, 'supersedes_adjustment_id' => 1000],
        ] as $invalid) {
            $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->insert($base + $invalid));
        }
        $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->insert($base + [
            'new_punched_at' => '2026-12-19 09:00:00',
        ]));

        DB::table('attendance_days')->insert([
            'employee_id' => $employeeId,
            'branch_id' => $branchId,
            'work_date' => '2026-12-19',
            'timezone' => 'America/Mexico_City',
            'status' => 'incomplete',
            'remainder_microseconds' => -59999999,
        ]);
        $this->assertSame(-59999999, DB::table('attendance_days')->where('employee_id', $employeeId)->value('remainder_microseconds'));
        foreach ([60000000, -60000000, 0.5] as $remainder) {
            $this->assertQueryFails(fn () => DB::table('attendance_days')->where('employee_id', $employeeId)->update(['remainder_microseconds' => $remainder]));
        }
        $this->assertQueryFails(fn () => DB::table('attendance_days')->where('employee_id', $employeeId)->update(['branch_id' => 999]));
        $unreferencedPunchId = DB::table('punches')->insertGetId([
            'employee_id' => $employeeId,
            'punched_at' => '2026-12-19 17:00:00',
            'direction' => 'out',
            'source' => 'web',
            'deduplication_key' => 'punch-2',
        ]);
        $this->assertQueryFails(fn () => DB::table('punches')->where('id', $unreferencedPunchId)->update(['direction' => 'in']), 'punches are immutable');
        $this->assertQueryFails(fn () => DB::table('punches')->where('id', $unreferencedPunchId)->delete(), 'punches are immutable');
        $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->where('id', $secondId)->update(['reason' => 'Changed']), 'attendance adjustments are immutable');
        $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->where('id', $secondId)->delete(), 'attendance adjustments are immutable');
        $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->where('id', $firstId)->delete());
        $this->assertSame(3, DB::table('attendance_adjustments')->count());
    }

    public function test_rollback_refuses_to_delete_operational_history(): void
    {
        $this->migrateLegacySchema();
        $migration = $this->migration();
        $migration->up();
        DB::table('attendance_adjustments')->insert([
            'employee_id' => 10,
            'adjusted_by_user_id' => 20,
            'work_date' => '2026-12-19',
            'delta_minutes' => -1,
            'reason' => 'Preserve history',
        ]);

        try {
            $migration->down();
            $this->fail('Rollback must refuse to discard attendance history.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('forward migration', $exception->getMessage());
        }

        $this->assertSame(-1, DB::table('attendance_adjustments')->value('delta_minutes'));
        $this->assertTrue(Schema::hasColumn('attendance_days', 'is_payroll_ready'));
    }

    public function test_replacements_must_match_the_original_target_and_cannot_fork(): void
    {
        $this->migrateLegacySchema();
        $legacyId = DB::table('attendance_adjustments')->insertGetId([
            'employee_id' => 10,
            'adjusted_by_user_id' => 20,
            'new_punched_at' => '2026-12-19 08:00:00',
            'reason' => 'Unlinked historical adjustment',
        ]);
        $this->migration()->up();

        $branchId = DB::table('branches')->insertGetId(['code' => 'HISTORY', 'name' => 'History']);
        DB::table('employees')->insert(['id' => 10, 'branch_id' => $branchId, 'employee_code' => 'H-10', 'name' => 'Employee']);
        $punchId = DB::table('punches')->insertGetId([
            'employee_id' => 10, 'punched_at' => '2026-12-19 08:00:00', 'direction' => 'in', 'source' => 'web', 'deduplication_key' => 'history-1',
        ]);
        $otherPunchId = DB::table('punches')->insertGetId([
            'employee_id' => 10, 'punched_at' => '2026-12-19 17:00:00', 'direction' => 'out', 'source' => 'web', 'deduplication_key' => 'history-2',
        ]);
        $daily = ['employee_id' => 10, 'adjusted_by_user_id' => 20, 'work_date' => '2026-12-19', 'delta_minutes' => 10, 'reason' => 'Correction'];
        $punch = ['employee_id' => 10, 'adjusted_by_user_id' => 20, 'punch_id' => $punchId, 'new_punched_at' => '2026-12-19 08:10:00', 'reason' => 'Correction'];
        $dailyId = DB::table('attendance_adjustments')->insertGetId($daily);
        $punchAdjustmentId = DB::table('attendance_adjustments')->insertGetId($punch);

        foreach ([
            array_replace($daily, ['employee_id' => 11, 'supersedes_adjustment_id' => $dailyId]),
            array_replace($daily, ['work_date' => '2026-12-20', 'supersedes_adjustment_id' => $dailyId]),
            array_replace($daily, ['supersedes_adjustment_id' => $punchAdjustmentId]),
            array_replace($punch, ['supersedes_adjustment_id' => $dailyId]),
            array_replace($punch, ['employee_id' => 11, 'supersedes_adjustment_id' => $punchAdjustmentId]),
            array_replace($punch, ['punch_id' => $otherPunchId, 'supersedes_adjustment_id' => $punchAdjustmentId]),
            array_replace($punch, ['supersedes_adjustment_id' => $legacyId]),
        ] as $invalid) {
            $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->insert($invalid), 'different employee or target');
        }

        $dailySuccessor = DB::table('attendance_adjustments')->insertGetId($daily + ['supersedes_adjustment_id' => $dailyId]);
        DB::table('attendance_adjustments')->insert($punch + ['supersedes_adjustment_id' => $punchAdjustmentId]);
        $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->insert($daily + ['supersedes_adjustment_id' => $dailyId]));
        $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->insert($punch + ['supersedes_adjustment_id' => $punchAdjustmentId]));
        $this->assertQueryFails(fn () => DB::table('attendance_adjustments')->insert([
            $daily + ['id' => 1001, 'supersedes_adjustment_id' => 1002],
            $daily + ['id' => 1002, 'supersedes_adjustment_id' => 1001],
        ]), 'adjustment predecessor does not exist');
        DB::table('attendance_adjustments')->insert($daily + ['supersedes_adjustment_id' => $dailySuccessor]);
        $this->assertSame('Unlinked historical adjustment', DB::table('attendance_adjustments')->where('id', $legacyId)->value('reason'));
    }

    public function test_concurrent_sqlite_replacements_cannot_create_a_fork(): void
    {
        $database = 'file:attendance_history_concurrency?mode=memory&cache=shared';
        config(['database.connections.attendance_migration_test.database' => $database]);
        DB::purge('attendance_migration_test');
        $this->migrateLegacySchema();
        $this->migration()->up();
        $predecessorId = DB::table('attendance_adjustments')->insertGetId([
            'employee_id' => 10, 'adjusted_by_user_id' => 20, 'work_date' => '2026-12-19',
            'delta_minutes' => 10, 'reason' => 'Original',
        ]);
        $competingConnection = new PDO('sqlite:'.$database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $competingConnection->exec('PRAGMA foreign_keys = ON');
        $competingConnection->exec('PRAGMA busy_timeout = 1');
        $insert = 'INSERT INTO attendance_adjustments (employee_id, adjusted_by_user_id, work_date, delta_minutes, reason, supersedes_adjustment_id) VALUES (?, ?, ?, ?, ?, ?)';
        $values = [10, 20, '2026-12-19', 5, 'Successor', $predecessorId];

        DB::beginTransaction();
        try {
            DB::insert($insert, $values);
            try {
                $competingConnection->prepare($insert)->execute($values);
                $this->fail('A concurrent SQLite writer must not create another successor.');
            } catch (PDOException $exception) {
                $this->assertStringContainsString('locked', $exception->getMessage());
            }
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        try {
            $competingConnection->prepare($insert)->execute($values);
            $this->fail('A committed successor must prevent a second successor.');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }
        $this->assertSame(1, DB::table('attendance_adjustments')->where('supersedes_adjustment_id', $predecessorId)->count());
    }

    public function test_existing_forks_abort_the_upgrade_without_removing_history(): void
    {
        $this->migrateLegacySchema();
        $migration = $this->migration();
        $migration->up();
        $predecessorId = DB::table('attendance_adjustments')->insertGetId([
            'employee_id' => 10, 'adjusted_by_user_id' => 20, 'work_date' => '2026-12-19',
            'delta_minutes' => 10, 'reason' => 'Original',
        ]);
        DB::statement('DROP INDEX attendance_adjustments_one_successor_idx');
        foreach ([5, 15] as $delta) {
            DB::table('attendance_adjustments')->insert([
                'employee_id' => 10, 'adjusted_by_user_id' => 20, 'work_date' => '2026-12-19',
                'delta_minutes' => $delta, 'reason' => 'Existing successor', 'supersedes_adjustment_id' => $predecessorId,
            ]);
        }

        $this->assertQueryFails(fn () => $migration->up(), 'UNIQUE constraint failed');
        $this->assertSame(2, DB::table('attendance_adjustments')->where('supersedes_adjustment_id', $predecessorId)->count());
    }

    public function test_locking_requires_a_complete_ready_day_without_blocking_legacy_cascades(): void
    {
        $this->migrateLegacySchema();
        $policyId = $this->createPolicy();
        DB::table('attendance_days')->insert([
            'employee_id' => 10,
            'work_date' => '2026-12-19',
            'policy_id' => $policyId,
            'timezone' => 'America/Mexico_City',
            'status' => 'present',
            'is_locked' => true,
        ]);
        $this->migration()->up();

        $legacy = DB::table('attendance_days')->where('employee_id', 10)->first();
        $this->assertSame(1, $legacy->is_locked);
        $this->assertSame(0, $legacy->is_payroll_ready);
        $this->assertSame(1, $legacy->requires_recalc);
        DB::table('attendance_days')->where('employee_id', 10)->update(['requires_recalc' => true]);

        $base = [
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
            $this->assertQueryFails(fn () => DB::table('attendance_days')->insert($base + ['employee_id' => 11] + $state), 'cannot lock incomplete attendance');
        }

        DB::table('attendance_days')->insert($base + [
            'employee_id' => 11,
            'is_payroll_ready' => true,
            'requires_recalc' => false,
            'status' => 'present',
            'incidents' => json_encode(['codes' => [], 'applied_limits' => ['weekly' => 2880]]),
        ]);
        DB::table('attendance_days')->where('employee_id', 11)->update([
            'requires_recalc' => true,
            'incidents' => json_encode(['codes' => ['locked_cascade_delta'], 'applied_limits' => ['weekly' => 2880]]),
        ]);
        $this->assertSame(1, DB::table('attendance_days')->where('employee_id', 11)->value('requires_recalc'));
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
            $this->assertQueryFails(fn () => DB::table('attendance_days')->where('employee_id', 11)->update($snapshotChange), 'locked attendance snapshot');
        }
        DB::table('attendance_days')->where('employee_id', 11)->update(['is_locked' => false]);

        foreach ($invalidStates as $state) {
            DB::table('attendance_days')->where('employee_id', 11)->update($state);
            $this->assertQueryFails(fn () => DB::table('attendance_days')->where('employee_id', 11)->update(['is_locked' => true]), 'cannot lock incomplete attendance');
        }

        DB::table('attendance_days')->where('employee_id', 11)->update([
            'is_locked' => true,
            'is_payroll_ready' => true,
            'requires_recalc' => false,
            'status' => 'present',
        ]);
        $this->assertSame(1, DB::table('attendance_days')->where('employee_id', 11)->value('is_locked'));
    }

    public function test_tenant_settings_have_safe_defaults_and_survive_repeated_migration(): void
    {
        $this->migrateLegacySchema();
        $migration = $this->migration();
        $migration->up();

        $settings = DB::table('tenant_attendance_settings')->sole();
        $this->assertSame('week_start_date', $settings->transition_week_rule);
        $this->assertSame('legal_cap', $settings->overtime_mode);
        $this->assertSame(0, DB::table('labor_law_policies')->count());

        DB::table('tenant_attendance_settings')->where('id', 1)->update([
            'transition_week_rule' => 'strict_jan1',
            'overtime_mode' => 'contract_shift',
        ]);
        $migration->up();

        $settings = DB::table('tenant_attendance_settings')->sole();
        $this->assertSame('strict_jan1', $settings->transition_week_rule);
        $this->assertSame('contract_shift', $settings->overtime_mode);
        $this->assertQueryFails(fn () => DB::table('tenant_attendance_settings')->where('id', 1)->update(['overtime_mode' => 'invalid']));
        $this->assertQueryFails(fn () => DB::table('tenant_attendance_settings')->where('id', 1)->update(['transition_week_rule' => 'invalid']));
        $this->assertQueryFails(fn () => DB::table('tenant_attendance_settings')->insert(['id' => 2]));
    }

    private function migrateLegacySchema(): void
    {
        foreach ([
            'database/migrations/2026_12_18_000000_create_labor_attendance_schema.php',
            'database/migrations/tenant/2026_12_19_061553_add_kiosk_pin_ingestion_to_tenant_schema.php',
            'database/migrations/tenant/2026_12_19_063953_add_tenant_workforce_schema.php',
        ] as $path) {
            $migration = require base_path($path);
            $migration->up();
        }
    }

    private function createPolicy(): int
    {
        return (int) DB::table('labor_law_policies')->insertGetId([
            'code' => 'TEST',
            'name' => 'Test policy',
            'effective_from' => '2026-01-01',
            'max_weekly_hours' => 48,
            'max_daily_diurnal_hours' => 8,
            'max_daily_nocturnal_hours' => 7,
            'max_daily_mixed_hours' => 7,
            'mandatory_rest_days_per_week' => 1,
            'max_overtime_hours_per_day' => 3,
            'max_overtime_days_per_week' => 3,
            'max_overtime_double_hours_per_week' => 9,
        ]);
    }

    private function migration(): object
    {
        return require base_path('database/migrations/tenant/2026_12_20_152159_add_attendance_reporting_schema.php');
    }

    private function assertQueryFails(callable $query, ?string $message = null): void
    {
        try {
            $query();
            $this->fail('The database should reject the invalid operation.');
        } catch (QueryException $exception) {
            if ($message !== null) {
                $this->assertStringContainsString($message, $exception->getMessage());
            } else {
                $this->addToAssertionCount(1);
            }
        }
    }
}
