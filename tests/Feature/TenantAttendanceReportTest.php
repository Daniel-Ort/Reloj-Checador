<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Tenancy\TenantProvisioner;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PDOException;
use Tests\TestCase;

class TenantAttendanceReportTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_FIXTURE_CONNECTION = 'tenant_attendance_report_fixture';

    private const POSTGRES_CONNECTION = 'tenant_attendance_report_postgres';

    private string $tenantDatabasePath;

    private array $postgresConnectionConfig = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->postgresConnectionConfig = config('database.connections.pgsql');
        $migration = require base_path('database/migrations/central/2026_12_18_000001_create_control_plane_schema.php');
        $migration->up();
        (require base_path('database/migrations/central/2026_12_20_173506_add_operation_id_to_tenant_databases.php'))->up();

        $this->tenantDatabasePath = database_path('tenant-report-'.Str::uuid().'.sqlite');
        touch($this->tenantDatabasePath);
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
        DB::purge(self::POSTGRES_CONNECTION);

        if (is_file($this->tenantDatabasePath)) {
            unlink($this->tenantDatabasePath);
        }

        parent::tearDown();
    }

    public function test_tenant_admin_and_manager_can_open_the_matrix_from_dashboard(): void
    {
        $admin = $this->createTenantUser();
        $manager = User::factory()->create();
        $tenantId = (int) DB::table('tenant_users')->where('user_id', $admin->id)->value('tenant_id');
        DB::table('tenant_users')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $manager->id,
            'role' => 'manager',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$admin, $manager] as $user) {
            $this->actingAs($user)->get(route('tenant.dashboard'))
                ->assertOk()
                ->assertSee(route('tenant.reports.attendance'), false);

            $this->get(route('tenant.reports.attendance'))
                ->assertOk()
                ->assertViewIs('tenant.reports.attendance');
        }
    }

    public function test_report_refuses_unauthenticated_employee_and_cross_tenant_access(): void
    {
        $this->get(route('tenant.reports.attendance'))
            ->assertRedirect(route('login'));

        $employee = $this->createTenantUser('employee');
        $this->actingAs($employee)->get(route('tenant.reports.attendance'))
            ->assertForbidden();

        $otherUser = User::factory()->create();
        $otherTenantId = $this->assignTestTenantRole($otherUser);
        $this->withSession(['active_tenant_id' => $otherTenantId])
            ->get(route('tenant.reports.attendance'))
            ->assertForbidden();
    }

    public function test_matrix_aggregates_multiple_days_by_employee_and_iso_week_without_truncating_minutes(): void
    {
        $user = $this->createTenantUser();
        $branchId = $this->createBranch('CENTRO', 'Centro');
        $adaId = $this->createEmployee($branchId, 'E-001', 'Ada Pérez');
        $brunoId = $this->createEmployee($branchId, 'E-002', 'Bruno Luna');

        $this->createAttendanceDay($adaId, $branchId, '2026-01-05', 481, 120, 1);
        $this->createAttendanceDay($adaId, $branchId, '2026-01-06', 502, 61, 2);
        $this->createAttendanceDay($adaId, $branchId, '2026-01-12', 480);
        $this->createAttendanceDay($brunoId, $branchId, '2026-01-05', 540, 60, 0);

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'range',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-18',
        ]))->assertOk();

        $groups = $response->viewData('groups');
        $this->assertSame(3, $groups->total());
        $adaWeek = $groups->first(fn (object $group): bool => $group->employee_id === $adaId
            && $group->iso_label === '2026-W02');
        $this->assertSame(983, $adaWeek->worked_minutes);
        $this->assertSame(799, $adaWeek->regular_minutes);
        $this->assertSame(181, $adaWeek->overtime_double_minutes);
        $this->assertSame(3, $adaWeek->overtime_triple_minutes);
        $this->assertSame('16:23', $adaWeek->worked_display);
        $this->assertSame('13:19', $adaWeek->regular_display);
        $this->assertNotNull($adaWeek->days[1]);
        $this->assertNotNull($adaWeek->days[2]);
        $this->assertNull($adaWeek->days[3]);
        $response->assertSee('2026-W02')
            ->assertSee('16:23')
            ->assertSee('13:19')
            ->assertSee('3:01')
            ->assertSee('Lunes')
            ->assertSee('Domingo');
    }

    public function test_iso_year_week_and_week_crossing_calendar_year_are_grouped_from_work_date(): void
    {
        $user = $this->createTenantUser();
        $branchId = $this->createBranch('CENTRO', 'Centro');
        $employeeId = $this->createEmployee($branchId, 'E-ISO', 'Especialista ISO');
        $this->createAttendanceDay($employeeId, $branchId, '2020-12-28', 480);
        $this->createAttendanceDay($employeeId, $branchId, '2021-01-01', 480);
        $this->createAttendanceDay($employeeId, $branchId, '2021-01-04', 480);

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'iso_week',
            'iso_year' => 2020,
            'iso_week' => 53,
        ]))->assertOk();

        $groups = $response->viewData('groups');
        $this->assertSame(1, $groups->total());
        $this->assertSame('2020-W53', $groups->first()->iso_label);
        $this->assertSame(960, $groups->first()->worked_minutes);
        $this->assertSame('2020-12-28', $groups->first()->days[1]->work_date);
        $this->assertSame('2021-01-01', $groups->first()->days[5]->work_date);

        $intersection = $this->get(route('tenant.reports.attendance', [
            'period' => 'iso_week',
            'date_from' => '2021-01-01',
            'date_to' => '2021-01-01',
            'iso_year' => 2020,
            'iso_week' => 53,
        ]))->assertOk();

        $this->assertSame(480, $intersection->viewData('groups')->first()->worked_minutes);
        $this->assertNull($intersection->viewData('groups')->first()->days[1]);
        $this->assertNotNull($intersection->viewData('groups')->first()->days[5]);

        $yearOnly = $this->get(route('tenant.reports.attendance', [
            'period' => 'iso_week',
            'iso_year' => 2020,
        ]))->assertOk();

        $this->assertSame(1, $yearOnly->viewData('groups')->total());
        $this->get(route('tenant.reports.attendance', [
            'period' => 'iso_week',
            'iso_year' => 2021,
            'iso_week' => 53,
        ]))->assertSessionHasErrors([
            'iso_week' => 'El año ISO 2021 solo tiene 52 semanas.',
        ]);
    }

    public function test_fortnight_and_other_date_filters_intersect_without_changing_labels(): void
    {
        $user = $this->createTenantUser();
        $branchId = $this->createBranch('CENTRO', 'Centro');
        $employeeId = $this->createEmployee($branchId, 'E-Q', 'Empleado Quincena');
        $this->createAttendanceDay($employeeId, $branchId, '2024-02-15', 480);
        $this->createAttendanceDay($employeeId, $branchId, '2024-02-16', 480);
        $this->createAttendanceDay($employeeId, $branchId, '2024-02-29', 480);
        $this->createAttendanceDay($employeeId, $branchId, '2024-03-01', 480);

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'fortnight',
            'fortnight_year' => 2024,
            'fortnight_month' => 2,
            'fortnight_half' => 2,
            'iso_year' => 2024,
            'date_from' => '2024-02-20',
            'date_to' => '2024-02-29',
        ]))->assertOk();

        $this->assertSame(1, $response->viewData('groups')->total());
        $response->assertSee('2024-02-Q2')
            ->assertSee('2024-W09')
            ->assertSee('2024-02-29')
            ->assertDontSee('2024-02-16')
            ->assertDontSee('2024-03-01');
    }

    public function test_invalid_mode_and_unbounded_iso_mode_are_rejected_instead_of_full_scanning(): void
    {
        $user = $this->createTenantUser();

        $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'not-a-period',
        ]))->assertSessionHasErrors('period');

        $this->get(route('tenant.reports.attendance', [
            'period' => 'iso_week',
        ]))->assertSessionHasErrors([
            'period' => 'Selecciona una restricción temporal válida para el tipo de periodo.',
        ]);

        $this->get(route('tenant.reports.attendance', [
            'period' => 'range',
        ]))->assertSessionHasErrors([
            'period' => 'Selecciona una restricción temporal válida para el tipo de periodo.',
        ]);
    }

    public function test_mode_switch_controls_default_dates_without_blocking_explicit_combinations(): void
    {
        $user = $this->createTenantUser();

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance'))->assertOk();

        $response->assertSee('data-period-group="range"', false)
            ->assertSee('data-period-group="iso_week"', false)
            ->assertSee('combine_temporal', false)
            ->assertSee('field.dataset.periodGroup !== selected', false)
            ->assertSee("form.addEventListener('submit', clearInactiveGroups)", false);
    }

    public function test_fortnight_groups_and_totals_are_per_employee_and_preserve_weekly_classification(): void
    {
        $user = $this->createTenantUser();
        $branchId = $this->createBranch('CENTRO', 'Centro');
        $adaId = $this->createEmployee($branchId, 'E-Q1', 'Ada Quincena');
        $brunoId = $this->createEmployee($branchId, 'E-Q2', 'Bruno Quincena');
        $this->createAttendanceDay($adaId, $branchId, '2024-02-19', 500, 60, 0);
        $this->createAttendanceDay($adaId, $branchId, '2024-02-26', 490, 30, 10);
        $this->createAttendanceDay(
            $adaId,
            $branchId,
            '2024-02-27',
            100,
            calculatedAt: null,
            isPayrollReady: false,
            requiresRecalc: true,
            incidents: ['missing_exit'],
        );
        $this->createAttendanceDay($brunoId, $branchId, '2024-02-28', 480);

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'fortnight',
            'fortnight_year' => 2024,
            'fortnight_month' => 2,
            'fortnight_half' => 2,
        ]))->assertOk();

        $groups = $response->viewData('groups');
        $this->assertSame(2, $groups->total());
        $ada = $groups->firstWhere('employee_id', $adaId);
        $bruno = $groups->firstWhere('employee_id', $brunoId);
        $this->assertSame('2024-02-Q2', $ada->iso_label);
        $this->assertCount(2, $ada->weeks);
        $this->assertSame(1090, $ada->worked_minutes);
        $this->assertNull($ada->regular_minutes);
        $this->assertFalse($ada->is_verified);
        $this->assertTrue($ada->weeks->contains(fn (object $week): bool => $week->iso_label === '2024-W09'));
        $this->assertTrue($bruno->is_verified);
        $response->assertSee('2024-02-Q2')
            ->assertSee('18:10')
            ->assertSee('N/D')
            ->assertSee('2024-W08')
            ->assertSee('2024-W09');
    }

    public function test_weekday_employee_and_historical_branch_filters_keep_the_complete_matrix_group(): void
    {
        $user = $this->createTenantUser();
        $currentBranchId = $this->createBranch('ACTUAL', 'Sucursal actual');
        $historicalBranchId = $this->createBranch('HIST', 'Sucursal histórica');
        $employeeId = $this->createEmployee($currentBranchId, 'E-SEL', 'Persona seleccionada');
        $otherEmployeeId = $this->createEmployee($currentBranchId, 'E-OTR', 'Otra persona');
        $this->createAttendanceDay($employeeId, $historicalBranchId, '2026-01-05', 480);
        $this->createAttendanceDay($employeeId, $historicalBranchId, '2026-01-06', 480);
        $this->createAttendanceDay($employeeId, null, '2026-01-12', 480);
        $this->createAttendanceDay($otherEmployeeId, $historicalBranchId, '2026-01-05', 480);

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'range',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'weekdays' => [1],
            'employee_id' => $employeeId,
            'branch_id' => $historicalBranchId,
        ]))->assertOk();

        $groups = $response->viewData('groups');
        $this->assertSame(1, $groups->total());
        $this->assertSame($employeeId, $groups->first()->employee_id);
        $this->assertSame('Sucursal histórica', $groups->first()->branches[0]);
        $this->assertNotNull($groups->first()->days[1]);
        $this->assertNull($groups->first()->days[2]);

        $currentBranch = $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'range',
            'date_from' => '2026-01-12',
            'date_to' => '2026-01-12',
            'employee_id' => $employeeId,
            'branch_id' => $currentBranchId,
        ]))->assertOk();
        $this->assertSame(0, $currentBranch->viewData('groups')->total());

        $withoutBranch = $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'range',
            'date_from' => '2026-01-12',
            'date_to' => '2026-01-12',
            'employee_id' => $employeeId,
        ]))->assertOk();
        $withoutBranch->assertSee('Sin sucursal registrada');
    }

    public function test_pending_recalculation_incidents_and_missing_classification_are_not_reported_as_verified(): void
    {
        $user = $this->createTenantUser();
        $branchId = $this->createBranch('CENTRO', 'Centro');
        $employeeId = $this->createEmployee($branchId, 'E-PEND', 'Pendiente');
        $this->createAttendanceDay($employeeId, $branchId, '2026-01-05', 500, 60, 10);
        $this->createAttendanceDay(
            $employeeId,
            $branchId,
            '2026-01-06',
            120,
            calculatedAt: null,
            isPayrollReady: false,
            requiresRecalc: true,
            incidents: ['missing_exit'],
        );

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'range',
            'date_from' => '2026-01-05',
            'date_to' => '2026-01-11',
        ]))->assertOk();

        $group = $response->viewData('groups')->first();
        $this->assertFalse($group->is_verified);
        $this->assertSame(620, $group->worked_minutes);
        $this->assertNull($group->regular_minutes);
        $this->assertSame('10:20', $group->worked_display);
        $this->assertFalse($group->days[2]->is_verified);
        $response->assertSee('10:20')
            ->assertSee('N/D')
            ->assertSee('El registro requiere recálculo.')
            ->assertSee('Falta marcación de salida.')
            ->assertSee('missing_exit')
            ->assertDontSee('Semana verificada');
    }

    public function test_failed_punch_recalculation_makes_employee_classification_pending_until_recovered(): void
    {
        $user = $this->createTenantUser();
        $branchId = $this->createBranch('CENTRO', 'Centro');
        $employeeId = $this->createEmployee($branchId, 'E-PEND', 'Pendiente');
        $otherId = $this->createEmployee($branchId, 'E-OK', 'Otra persona');
        $this->createAttendanceDay($employeeId, $branchId, '2026-01-05', 480);
        $this->createAttendanceDay($otherId, $branchId, '2026-01-05', 480);
        $connection = DB::connection(self::TENANT_FIXTURE_CONNECTION);
        $punchId = $connection->table('punches')->insertGetId([
            'employee_id' => $employeeId, 'punched_at' => '2026-01-05 15:00:00',
            'direction' => 'in', 'source' => 'web', 'deduplication_key' => 'failed-report-test',
        ]);
        $connection->table('attendance_recalculation_requests')->insert([
            'employee_id' => $employeeId, 'punch_id' => $punchId, 'status' => 'failed',
        ]);
        $filters = ['period' => 'range', 'date_from' => '2026-01-05', 'date_to' => '2026-01-11'];

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance', $filters))->assertOk();
        $response->assertSee('Hay 1 cálculo(s) pendientes o fallidos.')
            ->assertSee('los datos podrían estar desactualizados.');
        $groups = $response->viewData('groups');
        $this->assertFalse($groups->firstWhere('employee_id', $employeeId)->is_verified);
        $this->assertTrue($groups->firstWhere('employee_id', $otherId)->is_verified);

        try {
            $connection->table('attendance_days')->where('employee_id', $employeeId)->update(['is_locked' => true]);
            $this->fail('A day must not be locked while recalculations are pending.');
        } catch (QueryException) {
            $this->assertFalse((bool) $connection->table('attendance_days')->where('employee_id', $employeeId)->value('is_locked'));
        }

        $connection->table('attendance_recalculation_requests')->where('punch_id', $punchId)->update(['status' => 'completed']);
        $recovered = $this->get(route('tenant.reports.attendance', $filters))->assertOk();
        $this->assertTrue($recovered->viewData('groups')->firstWhere('employee_id', $employeeId)->is_verified);
        $recovered->assertDontSee('cálculo(s) pendientes o fallidos.');
    }

    public function test_locked_cascade_differences_are_visible_in_the_report(): void
    {
        $user = $this->createTenantUser();
        $branchId = $this->createBranch('CENTRO', 'Centro');
        $employeeId = $this->createEmployee($branchId, 'E-LOCK', 'Cerrada');
        $this->createAttendanceDay($employeeId, $branchId, '2026-01-05', 480, requiresRecalc: true);
        DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('attendance_days')
            ->where('employee_id', $employeeId)->update(['incidents' => json_encode([
                'codes' => ['locked_cascade_delta'],
                'locked_cascade_delta' => [[
                    'work_date' => '2026-01-05',
                    'delta' => ['worked_minutes' => 120, 'overtime_double_minutes' => -30],
                ]],
            ], JSON_THROW_ON_ERROR)]);

        $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'range', 'date_from' => '2026-01-05', 'date_to' => '2026-01-11',
        ]))->assertOk()->assertSee('Diferencias contra jornada cerrada 2026-01-05:')
            ->assertSee('trabajados: +120 min')->assertSee('dobles: -30 min')->assertSee('base: N/D');
    }

    public function test_pagination_counts_complete_employee_week_groups_and_preserves_filters(): void
    {
        $user = $this->createTenantUser();
        $branchId = $this->createBranch('CENTRO', 'Centro');

        for ($index = 1; $index <= 16; $index++) {
            $employeeId = $this->createEmployee(
                $branchId,
                'E-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT),
                'Empleado '.$index,
            );
            $this->createAttendanceDay($employeeId, $branchId, '2026-01-05', 480);
            $this->createAttendanceDay($employeeId, $branchId, '2026-01-06', 480);
        }

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'range',
            'date_from' => '2026-01-05',
            'date_to' => '2026-01-11',
        ]))->assertOk();

        $response->assertViewHas('groups', fn (LengthAwarePaginator $groups): bool => $groups->count() === 15
            && $groups->total() === 16
            && $groups->every(fn (object $group): bool => $group->days[1] !== null
                && $group->days[2] !== null
                && $group->worked_minutes === 960)
            && str_contains($groups->url(2), 'date_from=2026-01-05'));
    }

    public function test_filter_options_are_tenant_scoped_and_rendered_html_is_escaped(): void
    {
        $user = $this->createTenantUser();
        $branchId = $this->createBranch('XSS', 'Sucursal <script>alert("b")</script>');
        $employeeId = $this->createEmployee($branchId, 'E-XSS', 'Nombre <script>alert("e")</script>');
        $this->createAttendanceDay($employeeId, $branchId, '2026-01-05', 480);

        $this->actingAs($user)->get(route('tenant.reports.attendance', [
            'period' => 'range',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
            'employee_id' => 999999,
        ]))->assertSessionHasErrors([
            'employee_id' => 'El empleado seleccionado no pertenece a esta empresa.',
        ]);

        $this->get(route('tenant.reports.attendance', [
            'period' => 'range',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ]))
            ->assertOk()
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>alert("e")</script>', false);
    }

    public function test_default_date_is_today_in_mexico_city(): void
    {
        $user = $this->createTenantUser();
        $this->travelTo(Carbon::parse('2026-12-20 02:00:00', 'UTC'));

        $response = $this->actingAs($user)->get(route('tenant.reports.attendance'))->assertOk();

        $filters = $response->viewData('filters');
        $this->assertSame('2026-12-19', $filters['date_from']);
        $this->assertSame('2026-12-19', $filters['date_to']);
    }

    public function test_postgresql_iso_grouping_expression_matches_calendar_boundary(): void
    {
        if (getenv('RUN_POSTGRES_INTEGRATION_TESTS') !== '1' || ! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('La consulta real PostgreSQL requiere RUN_POSTGRES_INTEGRATION_TESTS=1 y pdo_pgsql.');
        }

        $config = $this->postgresConnectionConfig;
        $config['database'] = 'postgres';
        $config['url'] = null;
        config(['database.connections.'.self::POSTGRES_CONNECTION => $config]);
        DB::purge(self::POSTGRES_CONNECTION);

        try {
            $connection = DB::connection(self::POSTGRES_CONNECTION);
            $source = $connection->query()
                ->selectRaw('employee_id, work_date, worked_minutes')
                ->fromRaw(<<<'SQL'
                    (VALUES
                        (1, DATE '2020-12-28', 480),
                        (1, DATE '2021-01-01', 481),
                        (2, DATE '2021-01-04', 300)
                    ) AS attendance(employee_id, work_date, worked_minutes)
                    SQL);
            $groups = $connection->query()
                ->fromSub($source, 'attendance')
                ->select('employee_id')
                ->selectRaw('EXTRACT(ISOYEAR FROM work_date)::integer AS report_iso_year')
                ->selectRaw('EXTRACT(WEEK FROM work_date)::integer AS report_iso_week')
                ->selectRaw('SUM(worked_minutes)::integer AS worked_minutes')
                ->whereBetween('work_date', ['2020-12-28', '2021-01-10'])
                ->groupByRaw('employee_id, EXTRACT(ISOYEAR FROM work_date), EXTRACT(WEEK FROM work_date)')
                ->orderByDesc('report_iso_year')
                ->orderByDesc('report_iso_week')
                ->orderBy('employee_id')
                ->paginate(1);
        } catch (PDOException $exception) {
            $this->markTestSkipped('PostgreSQL no está disponible: '.$exception->getMessage());
        }

        $this->assertSame('pgsql', $connection->getDriverName());
        $this->assertSame(2, $groups->total());
        $this->assertCount(1, $groups->items());
        $firstGroup = $groups->first();
        $this->assertSame(2021, (int) $firstGroup->report_iso_year);
        $this->assertSame(1, (int) $firstGroup->report_iso_week);
        $this->assertSame(300, (int) $firstGroup->worked_minutes);

        $secondPage = $connection->query()
            ->fromSub($source, 'attendance')
            ->select('employee_id')
            ->selectRaw('EXTRACT(ISOYEAR FROM work_date)::integer AS report_iso_year')
            ->selectRaw('EXTRACT(WEEK FROM work_date)::integer AS report_iso_week')
            ->selectRaw('SUM(worked_minutes)::integer AS worked_minutes')
            ->whereBetween('work_date', ['2020-12-28', '2021-01-10'])
            ->groupByRaw('employee_id, EXTRACT(ISOYEAR FROM work_date), EXTRACT(WEEK FROM work_date)')
            ->orderByDesc('report_iso_year')
            ->orderByDesc('report_iso_week')
            ->orderBy('employee_id')
            ->paginate(1, ['*'], 'page', 2);
        $this->assertSame(2020, (int) $secondPage->first()->report_iso_year);
        $this->assertSame(53, (int) $secondPage->first()->report_iso_week);
        $this->assertSame(961, (int) $secondPage->first()->worked_minutes);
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
            'schema_version' => TenantProvisioner::SCHEMA_VERSION,
            'operation_id' => '1c6b8ee4-937a-4da6-83d7-c903151b1f02',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function createBranch(string $code, string $name): int
    {
        return (int) DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('branches')->insertGetId([
            'code' => $code,
            'name' => $name,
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

    private function createAttendanceDay(
        int $employeeId,
        ?int $branchId,
        string $date,
        int $workedMinutes,
        int $overtimeDouble = 0,
        int $overtimeTriple = 0,
        ?string $calculatedAt = '2026-01-31 12:00:00',
        bool $isPayrollReady = true,
        bool $requiresRecalc = false,
        array $incidents = [],
        string $status = 'present',
    ): void {
        DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('attendance_days')->insert([
            'employee_id' => $employeeId,
            'branch_id' => $branchId,
            'work_date' => $date,
            'iso_year' => Carbon::parse($date)->isoWeekYear(),
            'iso_week' => Carbon::parse($date)->isoWeek(),
            'policy_id' => 1,
            'timezone' => 'America/Mexico_City',
            'scheduled_minutes' => 480,
            'worked_minutes' => $workedMinutes,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'overtime_double_minutes' => $overtimeDouble,
            'overtime_triple_minutes' => $overtimeTriple,
            'status' => $status,
            'is_locked' => false,
            'calculated_at' => $calculatedAt,
            'is_payroll_ready' => $isPayrollReady,
            'requires_recalc' => $requiresRecalc,
            'incidents' => $incidents === [] ? null : json_encode(['codes' => $incidents], JSON_THROW_ON_ERROR),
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
            foreach ([
                'database/migrations/2026_12_18_000000_create_labor_attendance_schema.php',
                'database/migrations/tenant/2026_12_19_061553_add_kiosk_pin_ingestion_to_tenant_schema.php',
                'database/migrations/tenant/2026_12_19_063953_add_tenant_workforce_schema.php',
                'database/migrations/tenant/2026_12_20_152159_add_attendance_reporting_schema.php',
                'database/migrations/tenant/2026_12_20_154935_create_attendance_recalculation_requests_table.php',
            ] as $migrationPath) {
                $migration = require base_path($migrationPath);
                $migration->up();
            }

            DB::connection(self::TENANT_FIXTURE_CONNECTION)->table('labor_law_policies')->insert([
                'id' => 1,
                'code' => 'TEST',
                'name' => 'Política de prueba',
                'effective_from' => '2020-01-01',
                'effective_to' => null,
                'max_weekly_hours' => 48,
                'max_daily_diurnal_hours' => 8,
                'max_daily_nocturnal_hours' => 7,
                'max_daily_mixed_hours' => 7.5,
                'mandatory_rest_days_per_week' => 1,
                'max_overtime_hours_per_day' => 3,
                'max_overtime_days_per_week' => 3,
                'max_overtime_double_hours_per_week' => 9,
                'notes' => null,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::setDefaultConnection($originalDefault);
            DB::purge(self::TENANT_FIXTURE_CONNECTION);
        }
    }
}
