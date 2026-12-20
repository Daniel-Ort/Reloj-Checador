<?php

namespace App\Http\Controllers;

use App\Http\Requests\TenantAttendanceReportRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TenantAttendanceReportController extends Controller
{
    public function __invoke(Request $request): View
    {
        $reportRequest = new TenantAttendanceReportRequest($request);
        $filters = $reportRequest->validated();
        $tenant = DB::connection('tenant');
        $isoExpressions = $this->isoExpressions($tenant->getDriverName());
        $baseQuery = fn (): Builder => $this->filteredQuery($tenant, $filters, $reportRequest->dateIntervals(), $isoExpressions);
        $isFortnight = $filters['period'] === 'fortnight';

        $groups = $baseQuery()
            ->select([
                'attendance.employee_id',
                'employee.employee_code',
                'employee.name as employee_name',
            ])
            ->when($isFortnight, fn (Builder $query) => $query->selectRaw("'".str_replace("'", "''", $reportRequest->periodKey())."' AS report_period_key"))
            ->unless($isFortnight, fn (Builder $query) => $query
                ->selectRaw($isoExpressions['year'].' AS report_iso_year')
                ->selectRaw($isoExpressions['week'].' AS report_iso_week'))
            ->groupBy(array_filter([
                'attendance.employee_id',
                'employee.employee_code',
                'employee.name',
                $isFortnight ? null : DB::raw($isoExpressions['year']),
                $isFortnight ? null : DB::raw($isoExpressions['week']),
            ]))
            ->unless($isFortnight, fn (Builder $query) => $query
                ->orderByDesc('report_iso_year')
                ->orderByDesc('report_iso_week'))
            ->orderBy('employee.name')
            ->orderBy('attendance.employee_id')
            ->paginate(15)
            ->withQueryString();

        $keys = $groups->getCollection()->map(
            fn (object $group): string => $isFortnight
                ? $group->employee_id.':'.$group->report_period_key
                : $group->employee_id.':'.$group->report_iso_year.':'.$group->report_iso_week,
        )->all();

        $pendingRequests = $tenant->table('attendance_recalculation_requests')->whereIn('status', ['pending', 'failed']);
        $pendingCount = (clone $pendingRequests)->count();
        $pendingEmployees = (clone $pendingRequests)
            ->whereIn('employee_id', $groups->getCollection()->pluck('employee_id')->all())
            ->distinct()->pluck('employee_id')->mapWithKeys(fn ($id): array => [(int) $id => true]);
        $details = collect();

        if ($keys !== []) {
            $detailsQuery = $baseQuery()
                ->select([
                    'attendance.id',
                    'attendance.employee_id',
                    'attendance.work_date',
                    'attendance.status',
                    'attendance.worked_minutes',
                    'attendance.overtime_double_minutes',
                    'attendance.overtime_triple_minutes',
                    'attendance.calculated_at',
                    'attendance.is_payroll_ready',
                    'attendance.requires_recalc',
                    'attendance.incidents',
                    'branch.id as branch_id',
                    'branch.name as branch_name',
                ])
                ->selectRaw($isoExpressions['year'].' AS report_iso_year')
                ->selectRaw($isoExpressions['week'].' AS report_iso_week')
                ->where(function (Builder $query) use ($groups, $isoExpressions, $isFortnight): void {
                    foreach ($groups as $index => $group) {
                        $callback = function (Builder $groupQuery) use ($group, $isoExpressions, $isFortnight): void {
                            $groupQuery->where('attendance.employee_id', (int) $group->employee_id);

                            if (! $isFortnight) {
                                $groupQuery
                                    ->whereRaw($isoExpressions['year'].' = ?', [(int) $group->report_iso_year])
                                    ->whereRaw($isoExpressions['week'].' = ?', [(int) $group->report_iso_week]);
                            }
                        };

                        if ($index === 0) {
                            $query->where($callback);
                        } else {
                            $query->orWhere($callback);
                        }
                    }
                })
                ->orderBy('attendance.work_date');

            $details = $detailsQuery->get()->groupBy(fn (object $day): string => $isFortnight
                ? $day->employee_id.':'.$reportRequest->periodKey()
                : $day->employee_id.':'.$day->report_iso_year.':'.$day->report_iso_week);
        }

        $groups->through(fn (object $group): object => $isFortnight
            ? $this->aggregateFortnight(
                $group,
                $details->get($group->employee_id.':'.$group->report_period_key, collect()),
                $pendingEmployees->has((int) $group->employee_id),
            )
            : $this->aggregateGroup(
                $group,
                $details->get($group->employee_id.':'.$group->report_iso_year.':'.$group->report_iso_week, collect()),
                $pendingEmployees->has((int) $group->employee_id),
            ));

        return view('tenant.reports.attendance', [
            'groups' => $groups,
            'pendingCount' => $pendingCount,
            'employees' => $tenant->table('employees')
                ->orderBy('name')
                ->get(['id', 'employee_code', 'name']),
            'branches' => $tenant->table('branches')
                ->orderBy('name')
                ->get(['id', 'name']),
            'filters' => $filters,
            'periodLabel' => $reportRequest->periodLabel(),
            'isFortnight' => $isFortnight,
            'weekdays' => [
                1 => 'Lunes',
                2 => 'Martes',
                3 => 'Miércoles',
                4 => 'Jueves',
                5 => 'Viernes',
                6 => 'Sábado',
                7 => 'Domingo',
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int, array{start: CarbonImmutable, end: CarbonImmutable}>  $intervals
     * @param  array{year: string, week: string, weekday: string}  $isoExpressions
     */
    private function filteredQuery(
        ConnectionInterface $tenant,
        array $filters,
        array $intervals,
        array $isoExpressions,
    ): Builder {
        return $tenant->table('attendance_days as attendance')
            ->join('employees as employee', 'employee.id', '=', 'attendance.employee_id')
            ->leftJoin('branches as branch', 'branch.id', '=', 'attendance.branch_id')
            ->when($intervals !== [], function (Builder $query) use ($intervals): void {
                foreach ($intervals as $interval) {
                    $query->whereBetween('attendance.work_date', [
                        $interval['start']->toDateString(),
                        $interval['end']->toDateString(),
                    ]);
                }
            })
            ->when($filters['employee_id'] ?? null, fn (Builder $query, $employeeId) => $query
                ->where('attendance.employee_id', (int) $employeeId))
            ->when($filters['branch_id'] ?? null, fn (Builder $query, $branchId) => $query
                ->where('attendance.branch_id', (int) $branchId))
            ->when($filters['weekdays'] ?? null, function (Builder $query, $weekdays) use ($isoExpressions): void {
                $weekdays = array_map('intval', $weekdays);
                $query->whereRaw(
                    $isoExpressions['weekday'].' IN ('.implode(',', array_fill(0, count($weekdays), '?')).')',
                    $weekdays,
                );
            });
    }

    private function aggregateGroup(object $group, $days, bool $employeePending = false): object
    {
        $matrix = collect(range(1, 7))->mapWithKeys(fn (int $weekday): array => [$weekday => null])->all();
        $incidents = [];
        $branches = [];
        $lockedDeltas = [];
        $verified = true;
        $workedMinutes = 0;
        $regularMinutes = 0;
        $doubleMinutes = 0;
        $tripleMinutes = 0;

        foreach ($days as $day) {
            $date = CarbonImmutable::parse($day->work_date);
            $day->weekday = $date->isoWeekday();
            $day->worked_minutes = (int) $day->worked_minutes;
            $day->regular_minutes = (int) $day->worked_minutes
                - (int) $day->overtime_double_minutes
                - (int) $day->overtime_triple_minutes;
            $day->is_payroll_ready = (bool) $day->is_payroll_ready;
            $day->requires_recalc = (bool) $day->requires_recalc;
            $day->incidents_list = $this->incidentCodes($day->incidents);
            $day->warnings = [];
            $day->worked_display = $this->formatMinutes($day->worked_minutes);
            $day->regular_display = null;
            $day->double_display = null;
            $day->triple_display = null;

            if (! $day->is_payroll_ready) {
                $day->warnings[] = 'Clasificación pendiente para nómina.';
            }

            if ($day->requires_recalc) {
                $day->warnings[] = 'El registro requiere recálculo.';
            }

            if ($employeePending) {
                $day->warnings[] = 'Hay cálculos pendientes para este empleado; los datos podrían estar desactualizados.';
            }

            if ($day->calculated_at === null) {
                $day->warnings[] = 'El cálculo no está confirmado.';
            }

            if ($day->regular_minutes < 0) {
                $day->warnings[] = 'Las horas extra superan los minutos trabajados.';
            }

            if (in_array($day->status, ['absent', 'incomplete', 'missing'], true)) {
                $day->warnings[] = 'La jornada está faltante o incompleta.';
            }

            $day->is_verified = $day->is_payroll_ready
                && ! $employeePending
                && ! $day->requires_recalc
                && $day->calculated_at !== null
                && $day->regular_minutes >= 0
                && ! in_array($day->status, ['absent', 'incomplete', 'missing'], true);
            if ($day->is_verified) {
                $day->regular_display = $this->formatMinutes($day->regular_minutes);
                $day->double_display = $this->formatMinutes((int) $day->overtime_double_minutes);
                $day->triple_display = $this->formatMinutes((int) $day->overtime_triple_minutes);
            }
            $verified = $verified && $day->is_verified;
            $matrix[$day->weekday] = $day;
            $workedMinutes += $day->worked_minutes;
            $regularMinutes += $day->regular_minutes;
            $doubleMinutes += (int) $day->overtime_double_minutes;
            $tripleMinutes += (int) $day->overtime_triple_minutes;
            $incidents = [...$incidents, ...$day->incidents_list];
            $decoded = json_decode($day->incidents ?? 'null', true);
            foreach (is_array($decoded['locked_cascade_delta'] ?? null) ? $decoded['locked_cascade_delta'] : [] as $delta) {
                if (is_array($delta) && isset($delta['work_date']) && is_array($delta['delta'] ?? null)) {
                    $lockedDeltas[json_encode($delta, JSON_THROW_ON_ERROR)] = $delta;
                }
            }

            if ($day->branch_name !== null) {
                $branches[$day->branch_id] = $day->branch_name;
            } else {
                $branches['unknown'] = 'Sin sucursal registrada';
            }
        }

        $group->iso_label = sprintf('%04d-W%02d', $group->report_iso_year, $group->report_iso_week);
        $group->days = $matrix;
        $group->branches = array_values($branches);
        $group->locked_deltas = array_values($lockedDeltas);
        $group->incidents = collect($incidents)->unique()->values()->all();
        $group->incident_details = array_map(
            fn (string $code): array => ['code' => $code, 'description' => $this->incidentDescription($code)],
            $group->incidents,
        );
        $group->is_verified = $verified;
        $group->worked_minutes = $workedMinutes;
        $group->regular_minutes = $verified ? $regularMinutes : null;
        $group->overtime_double_minutes = $verified ? $doubleMinutes : null;
        $group->overtime_triple_minutes = $verified ? $tripleMinutes : null;
        $group->worked_display = $this->formatMinutes($workedMinutes);
        $group->regular_display = $verified ? $this->formatMinutes($regularMinutes) : null;
        $group->double_display = $verified ? $this->formatMinutes($doubleMinutes) : null;
        $group->triple_display = $verified ? $this->formatMinutes($tripleMinutes) : null;

        return $group;
    }

    private function aggregateFortnight(object $group, $days, bool $employeePending = false): object
    {
        $weeklyGroups = $days
            ->groupBy(fn (object $day): string => $day->report_iso_year.':'.$day->report_iso_week)
            ->map(function ($weekDays, string $key) use ($employeePending): object {
                [$year, $week] = array_map('intval', explode(':', $key));

                return $this->aggregateGroup((object) [
                    'report_iso_year' => $year,
                    'report_iso_week' => $week,
                ], $weekDays, $employeePending);
            })
            ->sortByDesc(fn (object $week): string => $week->iso_label)
            ->values();

        $verified = $weeklyGroups->isNotEmpty() && $weeklyGroups->every(fn (object $week): bool => $week->is_verified);
        $workedMinutes = $weeklyGroups->sum('worked_minutes');
        $regularMinutes = $weeklyGroups->sum(fn (object $week): int => (int) $week->regular_minutes);
        $doubleMinutes = $weeklyGroups->sum(fn (object $week): int => (int) $week->overtime_double_minutes);
        $tripleMinutes = $weeklyGroups->sum(fn (object $week): int => (int) $week->overtime_triple_minutes);

        $group->iso_label = $group->report_period_key;
        $group->weeks = $weeklyGroups;
        $group->branches = $weeklyGroups->flatMap->branches->unique()->values()->all();
        $group->locked_deltas = $weeklyGroups->flatMap->locked_deltas
            ->unique(fn (array $delta): string => json_encode($delta, JSON_THROW_ON_ERROR))->values()->all();
        $group->incident_details = $weeklyGroups->flatMap->incident_details->unique('code')->values()->all();
        $group->is_verified = $verified;
        $group->worked_minutes = $workedMinutes;
        $group->regular_minutes = $verified ? $regularMinutes : null;
        $group->overtime_double_minutes = $verified ? $doubleMinutes : null;
        $group->overtime_triple_minutes = $verified ? $tripleMinutes : null;
        $group->worked_display = $this->formatMinutes($workedMinutes);
        $group->regular_display = $verified ? $this->formatMinutes($regularMinutes) : null;
        $group->double_display = $verified ? $this->formatMinutes($doubleMinutes) : null;
        $group->triple_display = $verified ? $this->formatMinutes($tripleMinutes) : null;

        return $group;
    }

    /**
     * @return list<string>
     */
    private function incidentCodes(?string $incidents): array
    {
        if ($incidents === null || $incidents === '') {
            return [];
        }

        $decoded = json_decode($incidents, true);

        if (! is_array($decoded)) {
            return ['incidencia_no_estructurada'];
        }

        $codes = $decoded['codes'] ?? $decoded;

        return is_array($codes)
            ? array_values(array_filter($codes, 'is_string'))
            : ['incidencia_no_estructurada'];
    }

    private function incidentDescription(string $code): string
    {
        return match ($code) {
            'missing_exit' => 'Falta marcación de salida.',
            'unmatched_punch' => 'Existe una marcación sin pareja.',
            'incomplete_break' => 'El descanso está incompleto.',
            'overlapping_shift_assignments' => 'Se detectaron turnos asignados traslapados.',
            'missing_shift' => 'No hay turno asignado.',
            'missing_policy' => 'No hay política laboral vigente.',
            'unsupported_shift_type' => 'El tipo de turno no es compatible.',
            'unknown_break_payment' => 'No está definida la forma de pago del descanso.',
            'daily_overtime_limit_exceeded' => 'Se excedió el límite diario de horas extra.',
            'weekly_overtime_days_limit_exceeded' => 'Se excedió el límite semanal de días con horas extra.',
            'locked_cascade_delta' => 'Un ajuste sobre una jornada cerrada requiere recálculo.',
            'above_shift' => 'El tiempo trabajado supera el turno pactado.',
            'missing_absolute_daily_cap' => 'No está configurado el límite diario total para este año.',
            'exceeds_max_daily_cap' => 'Se excedió el límite diario total configurado.',
            'absolute_daily_cap_unverifiable' => 'No puede verificarse el límite diario por un descanso sin clasificación.',
            'break_pay_unknown' => 'No está definida la forma de pago del descanso.',
            'pending_classification' => 'La clasificación de horas está pendiente.',
            'invalid_2027_weekly_limit' => 'La política excede el límite semanal ordinario de 46 horas para 2027.',
            'weekly_hours_limit_exceeded' => 'Se excedió el límite semanal ordinario.',
            'weekly_double_limit_exceeded' => 'Se excedió el límite semanal de horas dobles.',
            default => 'Incidencia: '.$code,
        };
    }

    private function formatMinutes(int $minutes): string
    {
        return intdiv($minutes, 60).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @return array{year: string, week: string, weekday: string}
     */
    private function isoExpressions(string $driver): array
    {
        if ($driver === 'pgsql') {
            return [
                'year' => 'EXTRACT(ISOYEAR FROM attendance.work_date)::integer',
                'week' => 'EXTRACT(WEEK FROM attendance.work_date)::integer',
                'weekday' => 'EXTRACT(ISODOW FROM attendance.work_date)',
            ];
        }

        return [
            'year' => "CAST(strftime('%G', attendance.work_date) AS INTEGER)",
            'week' => "CAST(strftime('%V', attendance.work_date) AS INTEGER)",
            'weekday' => "((CAST(strftime('%w', attendance.work_date) AS INTEGER) + 6) % 7 + 1)",
        ];
    }
}
