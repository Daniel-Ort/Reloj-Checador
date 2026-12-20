<?php

namespace Tests\Feature;

use App\Services\WeeklyAttendanceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WeeklyAttendanceCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private int $employeeId;

    private int $shiftId;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            '2026_12_19_061553_add_kiosk_pin_ingestion_to_tenant_schema.php',
            '2026_12_19_063953_add_tenant_workforce_schema.php',
        ] as $migration) {
            (require database_path('migrations/tenant/'.$migration))->up();
        }
        if ($this->name() === 'test_ambiguous_legacy_adjustment_fails_closed') {
            DB::table('attendance_adjustments')->insert([
                'employee_id' => 1,
                'adjusted_by_user_id' => 1,
                'new_punched_at' => '2026-12-14 09:00:00+00:00',
                'reason' => 'Legacy adjustment',
            ]);
        }
        (require database_path('migrations/tenant/2026_12_20_152159_add_attendance_reporting_schema.php'))->up();
        (require database_path('migrations/tenant/2026_12_20_155848_create_tenant_daily_attendance_caps_table.php'))->up();

        $branchId = DB::table('branches')->insertGetId([
            'code' => 'TEST', 'name' => 'Test', 'is_active' => true,
        ]);
        $this->shiftId = DB::table('shifts')->insertGetId([
            'name' => 'Day', 'type' => 'diurna', 'start_time' => '09:00:00', 'end_time' => '17:00:00',
        ]);
        $this->employeeId = DB::table('employees')->insertGetId([
            'branch_id' => $branchId, 'employee_code' => 'E1', 'name' => 'Employee',
            'default_shift_id' => $this->shiftId, 'is_active' => true,
        ]);
        DB::table('labor_law_policies')->insert([
            'code' => 'P', 'name' => 'Policy', 'effective_from' => '2026-01-01',
            'max_weekly_hours' => 48, 'max_daily_diurnal_hours' => 8,
            'max_daily_nocturnal_hours' => 7, 'max_daily_mixed_hours' => 7.5,
            'mandatory_rest_days_per_week' => 1, 'max_overtime_hours_per_day' => 3,
            'max_overtime_days_per_week' => 3, 'max_overtime_double_hours_per_week' => 9,
            'is_active' => true,
        ]);
    }

    #[DataProvider('overtimeExamples')]
    public function test_weekly_classification_preserves_all_worked_minutes(array $durations, array $expected): void
    {
        foreach ($durations as $index => $minutes) {
            $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City')->addDays($index);
            $this->punch($start, 'in');
            $this->punch($start->addMinutes($minutes), 'out');
        }

        $this->calculate('2026-12-14');

        $rows = DB::table('attendance_days')->get();
        $this->assertSame($expected, [
            $rows->sum('worked_minutes') - $rows->sum('overtime_double_minutes') - $rows->sum('overtime_triple_minutes'),
            $rows->sum('overtime_double_minutes'),
            $rows->sum('overtime_triple_minutes'),
        ]);
        $this->assertSame(array_sum($durations), $rows->sum('worked_minutes'));
        $this->assertTrue($rows->every(fn ($row) => (bool) $row->is_payroll_ready));
    }

    public static function overtimeExamples(): array
    {
        return [
            [[480, 480, 480, 480, 600], [2400, 120, 0]],
            [[480, 480, 480, 480, 480, 480, 300], [2880, 300, 0]],
            [[600, 600, 600, 600, 600], [2400, 540, 60]],
        ];
    }

    public function test_shift_base_and_excess_do_not_change_legal_regular_minutes(): void
    {
        DB::table('shifts')->where('id', $this->shiftId)->update(['end_time' => '15:00:00']);
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(8), 'out');
        $this->punch($start->addDay(), 'in');
        $this->punch($start->addDay()->addHours(3), 'out');

        $this->calculate('2026-12-14');

        $days = DB::table('attendance_days')->orderBy('work_date')->get();
        $this->assertSame([360, 180], $days->pluck('base_minutes')->all());
        $this->assertSame([120, 0], $days->pluck('above_shift_minutes')->all());
        $this->assertSame(480, $days[0]->worked_minutes - $days[0]->overtime_double_minutes - $days[0]->overtime_triple_minutes);
        $this->assertContains('above_shift', json_decode($days[0]->incidents, true)['codes']);
        $this->assertNotContains('above_shift', json_decode($days[1]->incidents, true)['codes']);
    }

    #[DataProvider('overtimeModes')]
    public function test_overtime_mode_uses_the_approved_daily_threshold(string $mode, int $regular, int $double): void
    {
        DB::table('shifts')->where('id', $this->shiftId)->update(['end_time' => '15:00:00']);
        DB::table('tenant_attendance_settings')->where('id', 1)->update(['overtime_mode' => $mode]);
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(10), 'out');

        $this->calculate('2026-12-14');

        $day = DB::table('attendance_days')->first();
        $this->assertSame(600, $day->worked_minutes);
        $this->assertSame(360, $day->base_minutes);
        $this->assertSame(240, $day->above_shift_minutes);
        $this->assertSame($regular, $day->worked_minutes - $day->overtime_double_minutes - $day->overtime_triple_minutes);
        $this->assertSame($double, $day->overtime_double_minutes);
        $this->assertSame(0, $day->overtime_triple_minutes);
    }

    public static function overtimeModes(): array
    {
        return [
            ['legal_cap', 480, 120],
            ['contract_shift', 360, 240],
        ];
    }

    public function test_contract_and_weekly_excesses_do_not_double_count(): void
    {
        DB::table('shifts')->where('id', $this->shiftId)->update(['end_time' => '15:00:00']);
        DB::table('tenant_attendance_settings')->where('id', 1)->update(['overtime_mode' => 'contract_shift']);
        for ($index = 0; $index < 7; $index++) {
            $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City')->addDays($index);
            $this->punch($start, 'in');
            $this->punch($start->addHours(8), 'out');
        }

        $this->calculate('2026-12-14');

        $days = DB::table('attendance_days')->get();
        $this->assertSame(3360, $days->sum('worked_minutes'));
        $this->assertSame(540, $days->sum('overtime_double_minutes'));
        $this->assertSame(300, $days->sum('overtime_triple_minutes'));
    }

    public function test_contract_longer_than_legal_daily_limit_still_uses_legal_limit(): void
    {
        DB::table('shifts')->where('id', $this->shiftId)->update(['end_time' => '19:00:00']);
        DB::table('tenant_attendance_settings')->where('id', 1)->update(['overtime_mode' => 'contract_shift']);
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(9), 'out');

        $this->calculate('2026-12-14');

        $day = DB::table('attendance_days')->sole();
        $this->assertSame(540, $day->base_minutes);
        $this->assertSame(0, $day->above_shift_minutes);
        $this->assertSame(60, $day->overtime_double_minutes);
    }

    public function test_daily_cap_is_year_specific_configurable_and_never_truncates_worked_time(): void
    {
        $historical = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $approved = CarbonImmutable::parse('2027-01-04 09:00:00', 'America/Mexico_City');
        foreach ([$historical, $approved] as $start) {
            $this->punch($start, 'in');
            $this->punch($start->addMinutes(721), 'out');
        }
        $this->punch($approved->addDay(), 'in');
        $this->punch($approved->addDay()->addMinutes(720), 'out');

        $this->calculate('2026-12-14');
        $this->calculate('2027-01-04');

        $old = DB::table('attendance_days')->where('work_date', '2026-12-14')->sole();
        $current = DB::table('attendance_days')->where('work_date', '2027-01-04')->sole();
        $this->assertSame(721, $old->worked_minutes);
        $this->assertSame(721, $current->worked_minutes);
        $this->assertContains('missing_absolute_daily_cap', json_decode($old->incidents, true)['codes']);
        $this->assertNotContains('exceeds_max_daily_cap', json_decode($old->incidents, true)['codes']);
        $this->assertContains('exceeds_max_daily_cap', json_decode($current->incidents, true)['codes']);
        $this->assertSame(720, json_decode($current->incidents, true)['applied_limits']['absolute_daily_cap_minutes']);
        $boundary = DB::table('attendance_days')->where('work_date', '2027-01-05')->sole();
        $this->assertNotContains('exceeds_max_daily_cap', json_decode($boundary->incidents, true)['codes']);

        try {
            DB::table('tenant_daily_attendance_caps')->where('year', 2027)->update(['cap_minutes' => 750]);
            $this->fail('The 2027 daily cap must not exceed twelve hours.');
        } catch (QueryException) {
            $this->assertSame(720, DB::table('tenant_daily_attendance_caps')->where('year', 2027)->value('cap_minutes'));
        }

        DB::table('tenant_daily_attendance_caps')->where('year', 2027)->update(['cap_minutes' => 700]);
        $this->calculate('2027-01-04');
        $current = DB::table('attendance_days')->where('work_date', '2027-01-04')->sole();
        $this->assertContains('exceeds_max_daily_cap', json_decode($current->incidents, true)['codes']);
        $this->assertContains('exceeds_max_daily_cap', json_decode(DB::table('attendance_days')->where('work_date', '2027-01-05')->value('incidents'), true)['codes']);
        $this->assertSame(721, $current->worked_minutes);

        DB::table('tenant_daily_attendance_caps')->where('year', 2027)->delete();
        $this->calculate('2027-01-04');
        $current = DB::table('attendance_days')->where('work_date', '2027-01-04')->sole();
        $this->assertFalse((bool) $current->is_payroll_ready);
        $this->assertContains('missing_absolute_daily_cap', json_decode($current->incidents, true)['codes']);
    }

    public function test_2027_weekly_limit_requires_a_compatible_policy_and_classifies_six_days(): void
    {
        for ($index = 0; $index < 6; $index++) {
            $start = CarbonImmutable::parse('2027-01-04 09:00:00', 'America/Mexico_City')->addDays($index);
            $this->punch($start, 'in');
            $this->punch($start->addHours(8), 'out');
        }

        $this->calculate('2027-01-04');
        $days = DB::table('attendance_days')->get();
        $this->assertFalse((bool) $days->first()->is_payroll_ready);
        $this->assertContains('invalid_2027_weekly_limit', json_decode($days->first()->incidents, true)['codes']);

        DB::table('labor_law_policies')->where('code', 'P')->update(['max_weekly_hours' => 46]);
        $this->calculate('2027-01-04');
        $days = DB::table('attendance_days')->get();
        $this->assertTrue($days->every(fn ($day) => (bool) $day->is_payroll_ready));
        $this->assertSame(2880, $days->sum('worked_minutes'));
        $this->assertSame(120, $days->sum('overtime_double_minutes'));
        $this->assertSame(2760, $days->sum('worked_minutes') - $days->sum('overtime_double_minutes'));
    }

    public function test_unpaid_status_unknown_does_not_falsely_report_exceeding_the_daily_cap(): void
    {
        DB::table('employees')->where('id', $this->employeeId)->update(['default_shift_id' => null]);
        $start = CarbonImmutable::parse('2027-01-04 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(6), 'break_out');
        $this->punch($start->addHours(9), 'break_in');
        $this->punch($start->addHours(13), 'out');

        $this->calculate('2027-01-04');

        $day = DB::table('attendance_days')->sole();
        $incidents = json_decode($day->incidents, true)['codes'];
        $this->assertSame(780, $day->worked_minutes);
        $this->assertContains('absolute_daily_cap_unverifiable', $incidents);
        $this->assertNotContains('exceeds_max_daily_cap', $incidents);
        $this->assertFalse((bool) $day->is_payroll_ready);
    }

    public function test_overnight_break_and_subminute_remainder_are_preserved(): void
    {
        $start = CarbonImmutable::parse('2026-12-14 23:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addMinutes(30), 'break_out');
        $this->punch($start->addMinutes(40), 'break_in');
        $this->punch($start->addHour()->addSeconds(30), 'out');
        $next = $start->addDay();
        $this->punch($next, 'in');
        $this->punch($next->addSeconds(30), 'out');

        $this->calculate('2026-12-14');
        $rows = DB::table('attendance_days')->orderBy('work_date')->get();
        $this->assertSame(['2026-12-14', '2026-12-15'], $rows->pluck('work_date')->all());
        $this->assertSame([50, 1], $rows->pluck('worked_minutes')->all());
        $this->assertSame([30_000_000, 0], $rows->pluck('remainder_microseconds')->all());
    }

    public function test_missing_policy_and_incomplete_entry_keep_known_minutes_unclassified(): void
    {
        DB::table('labor_law_policies')->delete();
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addMinutes(90), 'break_out');

        $this->calculate('2026-12-14');

        $day = DB::table('attendance_days')->first();
        $this->assertSame(90, $day->worked_minutes);
        $this->assertSame(90, $day->base_minutes);
        $this->assertFalse((bool) $day->is_payroll_ready);
        $this->assertContains('missing_exit', json_decode($day->incidents, true)['codes']);
    }

    public function test_missing_shift_preserves_gross_time_without_assuming_break_payment(): void
    {
        DB::table('employees')->where('id', $this->employeeId)->update(['default_shift_id' => null]);
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(2), 'break_out');
        $this->punch($start->addHours(3), 'break_in');
        $this->punch($start->addHours(8), 'out');

        $this->calculate('2026-12-14');

        $day = DB::table('attendance_days')->first();
        $incidents = json_decode($day->incidents, true);
        $this->assertSame(480, $day->worked_minutes);
        $this->assertNull($day->base_minutes);
        $this->assertFalse((bool) $day->is_payroll_ready);
        $this->assertContains('missing_shift', $incidents['codes']);
        $this->assertContains('pending_classification', $incidents['codes']);
        $this->assertSame('gross_break_pay_unknown', $incidents['measurement']['kind']);
        $this->assertSame(3_600_000_000, $incidents['measurement']['break_microseconds']);
        $this->expectException(QueryException::class);
        DB::table('attendance_days')->where('id', $day->id)->update(['is_locked' => true]);
    }

    public function test_deltas_accumulate_until_explicitly_superseded(): void
    {
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(8), 'out');
        $first = $this->adjustment(20);
        $this->adjustment(30);
        $this->adjustment(10, $first);

        $this->calculate('2026-12-14');
        $this->calculate('2026-12-14');

        $this->assertSame(520, DB::table('attendance_days')->value('worked_minutes'));
        $this->assertSame(3, DB::table('attendance_adjustments')->count());
    }

    public function test_recalculation_is_idempotent_and_does_not_mutate_punches(): void
    {
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(8), 'out');
        $this->travelTo(new \DateTimeImmutable('2026-12-16 10:00:00+00:00'));
        $this->calculate('2026-12-14');
        $original = (array) DB::table('attendance_days')->first();
        $punches = DB::table('punches')->get()->toArray();
        $this->travelTo(new \DateTimeImmutable('2026-12-17 10:00:00+00:00'));

        $this->calculate('2026-12-14');

        $this->assertSame($original, (array) DB::table('attendance_days')->first());
        $this->assertEquals($punches, DB::table('punches')->get()->toArray());
    }

    public function test_latest_punch_adjustment_changes_effective_time_without_mutating_the_punch(): void
    {
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(8), 'out');
        $punch = DB::table('punches')->where('direction', 'out')->first();
        foreach ([9, 10] as $hours) {
            DB::table('attendance_adjustments')->insert([
                'employee_id' => $this->employeeId,
                'punch_id' => $punch->id,
                'adjusted_by_user_id' => 1,
                'new_punched_at' => $start->addHours($hours)->utc()->format('Y-m-d H:i:s.uP'),
                'reason' => 'Correction',
            ]);
        }

        $this->calculate('2026-12-14');

        $this->assertSame(600, DB::table('attendance_days')->value('worked_minutes'));
        $this->assertSame($punch->punched_at, DB::table('punches')->where('id', $punch->id)->value('punched_at'));
    }

    public function test_adjustment_dispatch_recalculates_both_entry_weeks_in_the_same_transaction(): void
    {
        $start = CarbonImmutable::parse('2026-12-20 23:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(2), 'out');
        $this->calculate('2026-12-20');
        $punchId = DB::table('punches')->where('direction', 'in')->value('id');

        DB::transaction(function () use ($punchId, $start): void {
            $id = DB::table('attendance_adjustments')->insertGetId([
                'employee_id' => $this->employeeId,
                'punch_id' => $punchId,
                'adjusted_by_user_id' => 1,
                'new_punched_at' => $start->addMinutes(90)->utc()->format('Y-m-d H:i:s.uP'),
                'reason' => 'Correction',
            ]);
            $calculator = app(WeeklyAttendanceCalculator::class);
            $this->assertSame(
                ['2026-12-20', '2026-12-21'],
                $calculator->affectedWorkDatesForAdjustment(DB::connection(), $this->employeeId, $id),
            );
            $calculator->recalculateForAdjustment(DB::connection(), $this->employeeId, $id);
        });

        $old = DB::table('attendance_days')->where('work_date', '2026-12-20')->first();
        $new = DB::table('attendance_days')->where('work_date', '2026-12-21')->first();
        $this->assertSame(0, $old->worked_minutes);
        $this->assertFalse((bool) $old->is_payroll_ready);
        $this->assertSame(30, $new->worked_minutes);
        $this->assertTrue((bool) $new->is_payroll_ready);
    }

    public function test_assignment_precedence_is_deterministic_and_overlap_is_reported(): void
    {
        $secondShift = DB::table('shifts')->insertGetId([
            'name' => 'Night', 'type' => 'nocturna', 'start_time' => '09:00:00', 'end_time' => '17:00:00',
        ]);
        foreach ([$this->shiftId, $secondShift] as $shiftId) {
            DB::table('employee_shift_assignments')->insert([
                'employee_id' => $this->employeeId, 'shift_id' => $shiftId,
                'effective_from' => '2026-12-01', 'work_days_mask' => '{}',
                'updated_at' => '2026-12-01 10:00:00',
            ]);
        }
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(8), 'out');

        $this->calculate('2026-12-14');

        $day = DB::table('attendance_days')->first();
        $this->assertSame($secondShift, $day->shift_id);
        $this->assertSame(480, $day->base_minutes);
        $this->assertSame(60, $day->overtime_double_minutes);
        $this->assertContains('overlapping_shift_assignments', json_decode($day->incidents, true)['codes']);
    }

    public function test_paid_break_is_not_subtracted_from_worked_time(): void
    {
        DB::table('shifts')->where('id', $this->shiftId)->update(['is_paid_break' => true]);
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(2), 'break_out');
        $this->punch($start->addHours(3), 'break_in');
        $this->punch($start->addHours(8), 'out');

        $this->calculate('2026-12-14');

        $this->assertSame(480, DB::table('attendance_days')->value('worked_minutes'));
    }

    public function test_ambiguous_legacy_adjustment_fails_closed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Ambiguous legacy adjustment');

        $this->calculate('2026-12-14');
    }

    public function test_strict_transition_selects_complete_policy_with_lowest_weekly_limit(): void
    {
        DB::table('labor_law_policies')->where('code', 'P')->update(['effective_to' => '2026-12-31']);
        DB::table('labor_law_policies')->insert([
            'code' => 'NEXT', 'name' => 'Next', 'effective_from' => '2027-01-01',
            'max_weekly_hours' => 46, 'max_daily_diurnal_hours' => 7,
            'max_daily_nocturnal_hours' => 6, 'max_daily_mixed_hours' => 6.5,
            'mandatory_rest_days_per_week' => 1, 'max_overtime_hours_per_day' => 3,
            'max_overtime_days_per_week' => 3, 'max_overtime_double_hours_per_week' => 9,
            'is_active' => true,
        ]);
        DB::table('tenant_attendance_settings')->where('id', 1)->update(['transition_week_rule' => 'strict_jan1']);
        $start = CarbonImmutable::parse('2026-12-28 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHours(8), 'out');

        $this->calculate('2026-12-28');

        $day = DB::table('attendance_days')->first();
        $this->assertSame(2760, $day->weekly_cap_minutes);
        $this->assertSame(480, $day->base_minutes);
        $this->assertSame(60, $day->overtime_double_minutes);
    }

    public function test_locked_result_is_preserved_and_the_cascade_is_marked(): void
    {
        for ($index = 0; $index < 6; $index++) {
            $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City')->addDays($index);
            $this->punch($start, 'in');
            $this->punch($start->addMinutes($index < 5 ? 600 : 480), 'out');
        }
        $this->calculate('2026-12-14');
        $locked = DB::table('attendance_days')->where('work_date', '2026-12-18')->first();
        DB::table('attendance_days')->where('id', $locked->id)->update(['is_locked' => true]);
        $this->adjustment(60);

        $this->calculate('2026-12-14');

        $after = DB::table('attendance_days')->where('id', $locked->id)->first();
        $next = DB::table('attendance_days')->where('work_date', '2026-12-19')->first();
        $this->assertSame($locked->worked_minutes, $after->worked_minutes);
        $this->assertSame($locked->overtime_double_minutes, $after->overtime_double_minutes);
        $this->assertSame($locked->overtime_triple_minutes, $after->overtime_triple_minutes);
        $this->assertTrue((bool) $after->requires_recalc);
        $this->assertTrue((bool) $next->requires_recalc);
        $this->assertFalse((bool) $next->is_payroll_ready);
        $this->assertContains('locked_cascade_delta', json_decode($next->incidents, true)['codes']);
        $lockedDelta = json_decode($after->incidents, true)['locked_cascade_delta'][0];
        $this->assertSame('2026-12-18', $lockedDelta['work_date']);
        $this->assertSame(60, $lockedDelta['snapshot']['overtime_double_minutes']);
        $this->assertSame(0, $lockedDelta['recalculated']['overtime_double_minutes']);
        $this->assertSame(-60, $lockedDelta['delta']['overtime_double_minutes']);
        $this->assertSame(60, $lockedDelta['delta']['overtime_triple_minutes']);
        $this->assertSame([$lockedDelta], json_decode($next->incidents, true)['locked_cascade_delta']);
    }

    public function test_historical_entry_branch_and_null_are_not_replaced_by_current_branch(): void
    {
        $oldBranch = DB::table('employees')->where('id', $this->employeeId)->value('branch_id');
        $newBranch = DB::table('branches')->insertGetId(['code' => 'NEW', 'name' => 'New', 'is_active' => true]);
        $start = CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Mexico_City');
        $this->punch($start, 'in');
        $this->punch($start->addHour(), 'out', $newBranch);
        $this->punch($start->addHours(2), 'in', $newBranch);
        $this->punch($start->addHours(3), 'out', $newBranch);
        $this->punch($start->addDay(), 'in', $oldBranch);
        $this->punch($start->addDay()->addHour(), 'out', $newBranch);
        DB::table('employees')->where('id', $this->employeeId)->update(['branch_id' => $newBranch]);

        $this->calculate('2026-12-14');

        $days = DB::table('attendance_days')->orderBy('work_date')->get();
        $this->assertNull($days[0]->branch_id);
        $this->assertSame($oldBranch, $days[1]->branch_id);
    }

    public function test_adjustment_without_entry_preserves_existing_branch_snapshot(): void
    {
        $oldBranch = DB::table('employees')->where('id', $this->employeeId)->value('branch_id');
        $newBranch = DB::table('branches')->insertGetId(['code' => 'NEW', 'name' => 'New', 'is_active' => true]);
        DB::table('attendance_days')->insert([
            'employee_id' => $this->employeeId,
            'work_date' => '2026-12-14',
            'branch_id' => $oldBranch,
            'timezone' => 'America/Mexico_City',
            'status' => 'present',
        ]);
        DB::table('employees')->where('id', $this->employeeId)->update(['branch_id' => $newBranch]);
        $this->adjustment(30);
        DB::table('attendance_adjustments')->insert([
            'employee_id' => $this->employeeId, 'adjusted_by_user_id' => 1,
            'work_date' => '2026-12-15', 'delta_minutes' => 30, 'reason' => 'Correction',
        ]);

        $this->calculate('2026-12-14');

        $days = DB::table('attendance_days')->orderBy('work_date')->get();
        $this->assertSame($oldBranch, $days[0]->branch_id);
        $this->assertNull($days[1]->branch_id);
    }

    private function punch(CarbonImmutable $time, string $direction, ?int $branchId = null): void
    {
        DB::table('punches')->insert([
            'employee_id' => $this->employeeId,
            'branch_id' => $branchId,
            'punched_at' => $time->utc()->format('Y-m-d H:i:s.uP'),
            'direction' => $direction,
            'source' => 'web',
            'deduplication_key' => uniqid('test-', true),
        ]);
    }

    private function adjustment(int $minutes, ?int $supersedes = null): int
    {
        return DB::table('attendance_adjustments')->insertGetId([
            'employee_id' => $this->employeeId,
            'adjusted_by_user_id' => 1,
            'work_date' => '2026-12-14',
            'delta_minutes' => $minutes,
            'supersedes_adjustment_id' => $supersedes,
            'reason' => 'Correction',
        ]);
    }

    private function calculate(string $date): void
    {
        app(WeeklyAttendanceCalculator::class)->recalculateWeeks(DB::connection(), $this->employeeId, [$date]);
    }
}
