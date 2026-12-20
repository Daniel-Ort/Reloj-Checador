<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use RuntimeException;

class WeeklyAttendanceCalculator
{
    private const TIMEZONE = 'America/Mexico_City';

    private const MINUTE = 60_000_000;

    /**
     * Recalculate all weeks potentially affected by a newly registered punch.
     */
    public function recalculateForPunch(Connection $connection, int $employeeId, int $punchId): void
    {
        $punch = $connection->table('punches')->where('id', $punchId)->where('employee_id', $employeeId)->first();

        if ($punch === null) {
            throw new RuntimeException('Punch does not belong to employee.');
        }

        $dates = [$this->localDate($punch->punched_at)];
        $adjustments = $connection->table('attendance_adjustments')->where('employee_id', $employeeId)
            ->orderBy('created_at')->orderBy('id')->get();
        $entry = null;
        foreach ($this->effectiveEvents($connection, $employeeId, $adjustments) as $event) {
            if ((int) $event->id === $punchId) {
                if ($entry !== null) {
                    $dates[] = $this->localDate($entry->effective_at);
                }
                break;
            }
            if ($event->direction === 'in') {
                $entry = $event;
            } elseif ($event->direction === 'out') {
                $entry = null;
            }
        }

        $this->recalculateWeeks($connection, $employeeId, $dates);
    }

    /**
     * Call inside the transaction that inserted the adjustment.
     */
    public function recalculateForAdjustment(Connection $connection, int $employeeId, int $adjustmentId): void
    {
        $dates = $this->affectedWorkDatesForAdjustment($connection, $employeeId, $adjustmentId);
        $this->recalculateWeeks($connection, $employeeId, $dates);
    }

    /**
     * The adjustment must be inserted in the current transaction, which must be
     * rolled back if the caller is not allowed to correct an affected day.
     *
     * @return list<string>
     */
    public function affectedWorkDatesForAdjustment(Connection $connection, int $employeeId, int $adjustmentId): array
    {
        if ($connection->transactionLevel() === 0) {
            throw new RuntimeException('Adjustment recalculation requires the insertion transaction.');
        }

        $employee = $connection->table('employees')->where('id', $employeeId)->lockForUpdate()->first();
        $adjustments = $connection->table('attendance_adjustments')->where('employee_id', $employeeId)
            ->orderBy('created_at')->orderBy('id')->get();
        $adjustment = $adjustments->firstWhere('id', $adjustmentId);
        if ($employee === null || $adjustment === null) {
            throw new RuntimeException('Adjustment does not belong to employee.');
        }
        $this->validateAdjustments($connection, $employeeId, $adjustments);
        $previousAdjustments = $adjustments->reject(fn ($item) => (int) $item->id === $adjustmentId);
        $before = $this->collectDays($connection, $employee, $previousAdjustments);
        $after = $this->collectDays($connection, $employee, $adjustments);
        $dates = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $date) {
            if (($before[$date] ?? null) !== ($after[$date] ?? null)) {
                $dates[] = $date;
            }
            if ($adjustment->punch_id !== null) {
                foreach ([$before[$date]['events'] ?? [], $after[$date]['events'] ?? []] as $events) {
                    if (in_array((int) $adjustment->punch_id, array_column($events, 'id'), true)) {
                        $dates[] = $date;
                    }
                }
            }
        }
        if ($adjustment->work_date !== null) {
            $dates[] = $adjustment->work_date;
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        return $dates;
    }

    /**
     * @param  list<string>  $affectedDates  Local dates before and after a correction.
     */
    public function recalculateWeeks(Connection $connection, int $employeeId, array $affectedDates): void
    {
        $connection->transaction(function () use ($connection, $employeeId, $affectedDates): void {
            $employee = $connection->table('employees')->where('id', $employeeId)->lockForUpdate()->first();

            if ($employee === null) {
                throw new RuntimeException('Employee does not exist in this tenant.');
            }

            $weeks = [];

            foreach ($affectedDates as $date) {
                $monday = CarbonImmutable::parse($date, self::TIMEZONE)->startOfWeek(CarbonImmutable::MONDAY);
                $weeks[$monday->toDateString()] = $monday;
            }

            ksort($weeks);
            $adjustments = $connection->table('attendance_adjustments')->where('employee_id', $employeeId)
                ->orderBy('created_at')->orderBy('id')->get();
            $this->validateAdjustments($connection, $employeeId, $adjustments);
            $days = $this->collectDays($connection, $employee, $adjustments);

            foreach ($weeks as $monday) {
                $this->persistWeek($connection, $employee, $monday, $days);
            }
        });
    }

    private function localDate(string $timestamp): string
    {
        return CarbonImmutable::parse($timestamp, 'UTC')->setTimezone(self::TIMEZONE)->toDateString();
    }

    private function microseconds(string $timestamp): int
    {
        $time = CarbonImmutable::parse($timestamp, 'UTC');

        return ((int) $time->format('U') * 1_000_000) + (int) $time->format('u');
    }

    private function validateAdjustments(Connection $connection, int $employeeId, $adjustments): void
    {
        $byId = $adjustments->keyBy('id');
        $punchIds = $connection->table('punches')->where('employee_id', $employeeId)->pluck('id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();
        $superseded = [];

        foreach ($adjustments as $adjustment) {
            if ($adjustment->punch_id === null && $adjustment->new_punched_at !== null
                && $adjustment->work_date === null && $adjustment->delta_minutes === null) {
                throw new AttendanceRecalculationException(
                    'legacy_adjustment_ambiguous',
                    "Ambiguous legacy adjustment {$adjustment->id} requires manual resolution.",
                );
            }
            if ($adjustment->punch_id !== null && ! isset($punchIds[(int) $adjustment->punch_id])) {
                throw new RuntimeException("Adjustment {$adjustment->id} references a different employee's punch.");
            }
            if ($adjustment->supersedes_adjustment_id === null) {
                continue;
            }
            $targetId = (int) $adjustment->supersedes_adjustment_id;
            $target = $byId->get($targetId);
            if ($target === null || isset($superseded[$targetId])
                || (int) $target->id >= (int) $adjustment->id
                || (string) $target->punch_id !== (string) $adjustment->punch_id
                || (string) $target->work_date !== (string) $adjustment->work_date) {
                throw new RuntimeException("Invalid supersession on adjustment {$adjustment->id}.");
            }
            $superseded[$targetId] = true;
        }
    }

    private function collectDays(Connection $connection, object $employee, $adjustments): array
    {
        $superseded = [];
        $days = [];

        foreach ($adjustments as $adjustment) {
            if ($adjustment->supersedes_adjustment_id !== null) {
                $superseded[(int) $adjustment->supersedes_adjustment_id] = true;
            }
        }

        foreach ($adjustments as $adjustment) {
            if (isset($superseded[(int) $adjustment->id])) {
                continue;
            }

            if ($adjustment->punch_id === null && $adjustment->work_date !== null && $adjustment->delta_minutes !== null) {
                $date = (string) $adjustment->work_date;
                $days[$date]['delta'] = ($days[$date]['delta'] ?? 0) + (int) $adjustment->delta_minutes;
            }
        }

        $events = $this->effectiveEvents($connection, (int) $employee->id, $adjustments);
        $session = null;

        foreach ($events as $event) {
            $time = $this->microseconds($event->effective_at);
            $direction = $event->direction;

            if ($direction === 'in') {
                if ($session !== null) {
                    $days[$session['date']]['incidents'][] = 'missing_exit';
                }

                $date = $this->localDate($event->effective_at);
                $days[$date] ??= [];
                if (! array_key_exists('branch_id', $days[$date])) {
                    $days[$date]['branch_id'] = $event->branch_id ?? null;
                }
                $days[$date]['has_entry'] = true;
                $days[$date]['events'][] = ['id' => (int) $event->id, 'time' => $event->effective_at];
                $session = ['date' => $date, 'active_since' => $time, 'break_since' => null];

                continue;
            }

            if ($session === null) {
                $date = $this->localDate($event->effective_at);
                $days[$date]['incidents'][] = 'unmatched_punch';
                $days[$date]['events'][] = ['id' => (int) $event->id, 'time' => $event->effective_at];

                continue;
            }

            $date = $session['date'];
            $days[$date]['events'][] = ['id' => (int) $event->id, 'time' => $event->effective_at];

            if ($direction === 'break_out' && $session['active_since'] !== null) {
                $days[$date]['microseconds'] = ($days[$date]['microseconds'] ?? 0) + $time - $session['active_since'];
                $session['active_since'] = null;
                $session['break_since'] = $time;
            } elseif ($direction === 'break_in' && $session['break_since'] !== null) {
                $days[$date]['break_microseconds'] = ($days[$date]['break_microseconds'] ?? 0) + $time - $session['break_since'];
                $session['active_since'] = $time;
                $session['break_since'] = null;
            } elseif ($direction === 'out') {
                if ($session['active_since'] !== null) {
                    $days[$date]['microseconds'] = ($days[$date]['microseconds'] ?? 0) + $time - $session['active_since'];
                } else {
                    $days[$date]['incidents'][] = 'incomplete_break';
                }
                $session = null;
            } else {
                $days[$date]['incidents'][] = 'unmatched_punch';
            }
        }

        if ($session !== null) {
            $days[$session['date']]['incidents'][] = 'missing_exit';
        }

        return $days;
    }

    private function effectiveEvents(Connection $connection, int $employeeId, $adjustments): iterable
    {
        $superseded = [];
        $corrections = [];
        foreach ($adjustments as $adjustment) {
            if ($adjustment->supersedes_adjustment_id !== null) {
                $superseded[(int) $adjustment->supersedes_adjustment_id] = true;
            }
        }
        foreach ($adjustments as $adjustment) {
            if ($adjustment->punch_id !== null && ! isset($superseded[(int) $adjustment->id])) {
                $corrections[(int) $adjustment->punch_id] = $adjustment->new_punched_at;
            }
        }

        return $connection->table('punches')->where('employee_id', $employeeId)->get()->map(function ($punch) use ($corrections) {
            $punch->effective_at = $corrections[(int) $punch->id] ?? $punch->punched_at;

            return $punch;
        })->sortBy(fn ($punch) => [$this->microseconds($punch->effective_at), (int) $punch->id])->values();
    }

    private function persistWeek(Connection $connection, object $employee, CarbonImmutable $monday, array $days): void
    {
        $start = $monday->toDateString();
        $end = $monday->addDays(6)->toDateString();
        $settings = $connection->table('tenant_attendance_settings')->where('id', 1)->first();
        $overtimeMode = $settings->overtime_mode ?? 'legal_cap';
        $policy = $this->selectPolicy($connection, $monday);
        $applies2027Limit = $monday->year === 2027
            || ($monday->year === 2026 && $monday->addDays(6)->year === 2027
                && ($settings->transition_week_rule ?? 'week_start_date') === 'strict_jan1');
        $invalid2027Policy = $policy !== null && $applies2027Limit
            && $this->hoursToMicroseconds($policy->max_weekly_hours) > 46 * 60 * self::MINUTE;
        $caps = $connection->table('tenant_daily_attendance_caps')
            ->whereIn('year', array_unique([(int) $monday->format('Y'), (int) $monday->addDays(6)->format('Y')]))
            ->pluck('cap_minutes', 'year');
        $existing = $connection->table('attendance_days')->where('employee_id', $employee->id)
            ->whereBetween('work_date', [$start, $end])->lockForUpdate()->get()->keyBy('work_date');
        $dates = array_unique(array_merge(
            array_filter(array_keys($days), fn ($date) => $date >= $start && $date <= $end),
            $existing->filter(fn ($row) => $row->calculated_at !== null && in_array($row->status, ['present', 'incomplete'], true))->keys()->all(),
        ));
        foreach ($existing as $date => $day) {
            if (! isset($days[$date]) && (int) $day->worked_minutes > 0
                && ($day->calculated_at === null || ! in_array($day->status, ['present', 'incomplete'], true))) {
                throw new RuntimeException("Cannot reconstruct historic attendance on {$date}.");
            }
        }
        sort($dates);

        $rows = [];
        $weekReady = $policy !== null && ! $invalid2027Policy;

        foreach ($dates as $date) {
            $day = $days[$date] ?? [];
            $shiftSelection = $this->selectShift($connection, $employee, $date);
            $shift = $shiftSelection['shift'];
            $incidents = $day['incidents'] ?? [];

            if ($day === [] && $existing->has($date)) {
                $incidents[] = 'no_events_after_correction';
            }
            if ($shiftSelection['overlap']) {
                $incidents[] = 'overlapping_shift_assignments';
            }
            if ($shift === null) {
                $incidents[] = 'missing_shift';
            }
            if ($policy === null) {
                $incidents[] = 'missing_policy';
            }
            if ($invalid2027Policy) {
                $incidents[] = 'invalid_2027_weekly_limit';
            }
            if ($shift !== null && ! in_array($shift->type, ['diurna', 'nocturna', 'mixta'], true)) {
                $incidents[] = 'unsupported_shift_type';
            }

            $worked = ($day['microseconds'] ?? 0) + (($day['delta'] ?? 0) * self::MINUTE);
            $breakPayUnknown = $shift === null && ($day['break_microseconds'] ?? 0) > 0;
            if ($shift !== null && $shift->is_paid_break) {
                $worked += $day['break_microseconds'] ?? 0;
            } elseif ($breakPayUnknown) {
                $worked += $day['break_microseconds'];
                $incidents[] = 'break_pay_unknown';
            }
            if ($worked < 0) {
                throw new RuntimeException("Negative adjusted duration on {$date}.");
            }
            $absoluteCap = $caps->get((int) substr($date, 0, 4));
            if ($absoluteCap === null) {
                $incidents[] = 'missing_absolute_daily_cap';
            } else {
                $knownWorked = $worked - ($breakPayUnknown ? $day['break_microseconds'] : 0);
                if ($knownWorked > (int) $absoluteCap * self::MINUTE) {
                    $incidents[] = 'exceeds_max_daily_cap';
                } elseif ($breakPayUnknown && $worked > (int) $absoluteCap * self::MINUTE) {
                    $incidents[] = 'absolute_daily_cap_unverifiable';
                }
            }
            $blockingIncidents = ['missing_exit', 'incomplete_break', 'unmatched_punch', 'missing_shift', 'missing_policy', 'unsupported_shift_type', 'no_events_after_correction'];
            $ready = array_intersect($incidents, $blockingIncidents) === []
                && ! ($absoluteCap === null && str_starts_with($date, '2027-'));
            $weekReady = $weekReady && $ready;
            $rows[$date] = compact('day', 'shift', 'worked', 'incidents', 'ready', 'breakPayUnknown', 'absoluteCap');
        }

        $cumulativeWorked = 0;
        $cumulativeDailyExcess = 0;
        $cumulativeExcess = 0;
        $remainder = 0;
        $overtimeDays = 0;
        $cascade = false;
        $cascadeDeltas = [];

        foreach ($rows as $date => $row) {
            $cumulativeWorked += $row['worked'];
            $shift = $row['shift'];
            $incidents = $row['incidents'];
            $dailyLimit = null;
            $scheduledMinutes = null;
            $doubleMinutes = 0;
            $tripleMinutes = 0;
            $baseMinutes = null;
            $weeklyCap = null;
            $snapshot = null;
            $regularMicroseconds = $row['worked'];
            $doubleMicroseconds = 0;
            $tripleMicroseconds = 0;

            if ($shift !== null) {
                $scheduledMinutes = $this->scheduledMinutes($shift);
            }

            if ($weekReady) {
                $dailyField = match ($shift->type) {
                    'diurna' => 'max_daily_diurnal_hours',
                    'nocturna' => 'max_daily_nocturnal_hours',
                    'mixta' => 'max_daily_mixed_hours',
                };
                $legalDailyLimit = $this->hoursToMicroseconds($policy->{$dailyField});
                $dailyLimit = $overtimeMode === 'contract_shift'
                    ? min($legalDailyLimit, $scheduledMinutes * self::MINUTE)
                    : $legalDailyLimit;
                $weeklyLimit = $this->hoursToMicroseconds($policy->max_weekly_hours);
                $doubleLimit = $this->hoursToMicroseconds($policy->max_overtime_double_hours_per_week);
                $weeklyCap = intdiv($weeklyLimit, self::MINUTE);
                $cumulativeDailyExcess += max(0, $row['worked'] - $dailyLimit);
                $newExcess = max($cumulativeDailyExcess, max(0, $cumulativeWorked - $weeklyLimit));
                $dayExcess = $newExcess - $cumulativeExcess;
                $doubleMicroseconds = min($dayExcess, max(0, $doubleLimit - $cumulativeExcess));
                $tripleMicroseconds = $dayExcess - $doubleMicroseconds;
                $regularMicroseconds = $row['worked'] - $dayExcess;
                $cumulativeExcess = $newExcess;
                if ($dayExcess > 0) {
                    $overtimeDays++;
                }
                if ($dayExcess > $this->hoursToMicroseconds($policy->max_overtime_hours_per_day)) {
                    $incidents[] = 'daily_overtime_limit_exceeded';
                }
                if ($overtimeDays > (int) $policy->max_overtime_days_per_week) {
                    $incidents[] = 'weekly_overtime_days_limit_exceeded';
                }
                if ($cumulativeWorked > $weeklyLimit) {
                    $incidents[] = 'weekly_hours_limit_exceeded';
                }
                if ($cumulativeExcess > $doubleLimit) {
                    $incidents[] = 'weekly_double_limit_exceeded';
                }
                $snapshot = [
                    'daily_limit_microseconds' => $dailyLimit,
                    'legal_daily_limit_microseconds' => $legalDailyLimit,
                    'overtime_mode' => $overtimeMode,
                    'weekly_limit_microseconds' => $weeklyLimit,
                    'double_limit_microseconds' => $doubleLimit,
                    'daily_overtime_limit_microseconds' => $this->hoursToMicroseconds($policy->max_overtime_hours_per_day),
                    'overtime_days_limit' => (int) $policy->max_overtime_days_per_week,
                    'mandatory_rest_days_per_week' => (int) $policy->mandatory_rest_days_per_week,
                ];
            }

            $regularMinutes = intdiv($remainder + $regularMicroseconds, self::MINUTE);
            $remainder = ($remainder + $regularMicroseconds) % self::MINUTE;
            $doubleMinutes = intdiv($remainder + $doubleMicroseconds, self::MINUTE);
            $remainder = ($remainder + $doubleMicroseconds) % self::MINUTE;
            $tripleMinutes = intdiv($remainder + $tripleMicroseconds, self::MINUTE);
            $remainder = ($remainder + $tripleMicroseconds) % self::MINUTE;
            $workedMinutes = $regularMinutes + $doubleMinutes + $tripleMinutes;
            $baseMinutes = $scheduledMinutes === null ? null : min($workedMinutes, $scheduledMinutes);
            $aboveShiftMinutes = $scheduledMinutes === null ? null : max(0, $workedMinutes - $scheduledMinutes);
            if ($aboveShiftMinutes !== null && $aboveShiftMinutes > 0) {
                $incidents[] = 'above_shift';
            }
            if (! $weekReady) {
                $incidents[] = 'pending_classification';
            }

            $snapshot ??= [];
            $snapshot['absolute_daily_cap_minutes'] = $row['absoluteCap'] === null ? null : (int) $row['absoluteCap'];
            $snapshot['absolute_daily_cap_year'] = (int) substr($date, 0, 4);
            $incidentDetails = [
                'codes' => array_values(array_unique($incidents)),
                'applied_limits' => $snapshot,
            ];
            if ($row['breakPayUnknown']) {
                $incidentDetails['measurement'] = [
                    'kind' => 'gross_break_pay_unknown',
                    'break_microseconds' => $row['day']['break_microseconds'],
                ];
            }

            $old = $existing->get($date);
            $branchId = array_key_exists('branch_id', $row['day'])
                ? $row['day']['branch_id']
                : ($old->branch_id ?? null);
            $attributes = [
                'branch_id' => $branchId,
                'shift_id' => $shift->id ?? null,
                'policy_id' => $policy->id ?? null,
                'timezone' => self::TIMEZONE,
                'iso_year' => (int) $monday->format('o'),
                'iso_week' => (int) $monday->format('W'),
                'weekly_cap_minutes' => $weeklyCap,
                'scheduled_minutes' => $scheduledMinutes ?? 0,
                'worked_minutes' => $workedMinutes,
                'base_minutes' => $baseMinutes,
                'above_shift_minutes' => $aboveShiftMinutes,
                'overtime_double_minutes' => $doubleMinutes,
                'overtime_triple_minutes' => $tripleMinutes,
                'remainder_microseconds' => $remainder,
                'status' => $row['ready'] ? 'present' : 'incomplete',
                'is_payroll_ready' => $weekReady && ! $cascade,
                'requires_recalc' => $cascade,
                'incidents' => json_encode($incidentDetails, JSON_THROW_ON_ERROR),
                'calculated_at' => now(),
                'updated_at' => now(),
            ];
            if ($old !== null && ! in_array($old->status, ['present', 'incomplete'], true)) {
                $attributes['status'] = $old->status;
            }

            if ($old !== null && $old->is_locked) {
                $changed = $this->attributesDiffer($old, $attributes);
                if ($changed || $cascade) {
                    $delta = $this->lockedDelta($date, $old, $attributes);
                    if ($changed && (! $cascade || $delta['snapshot'] !== $delta['recalculated'])) {
                        $cascadeDeltas[] = $delta;
                    }
                    $cascade = true;
                    $previous = json_decode($old->incidents ?? '[]', true) ?: [];
                    $previous = array_is_list($previous) ? ['codes' => $previous] : $previous;
                    $previous['codes'] = array_values(array_unique([...($previous['codes'] ?? []), 'locked_cascade_delta']));
                    $previous['locked_cascade_delta'] = $cascadeDeltas;
                    $connection->table('attendance_days')->where('id', $old->id)->update([
                        'requires_recalc' => true,
                        'incidents' => json_encode($previous, JSON_THROW_ON_ERROR),
                    ]);
                }

                continue;
            }

            if ($cascade) {
                $attributes['requires_recalc'] = true;
                $attributes['is_payroll_ready'] = false;
                $incidents[] = 'locked_cascade_delta';
                $incidentDetails['codes'] = array_values(array_unique($incidents));
                $incidentDetails['locked_cascade_delta'] = $cascadeDeltas;
                $attributes['incidents'] = json_encode($incidentDetails, JSON_THROW_ON_ERROR);
            }

            if ($old === null) {
                $connection->table('attendance_days')->insert([
                    'employee_id' => $employee->id,
                    'work_date' => $date,
                    'created_at' => now(),
                    ...$attributes,
                ]);
            } elseif ($this->attributesDiffer($old, $attributes)) {
                $connection->table('attendance_days')->where('id', $old->id)->update($attributes);
            }
        }
    }

    private function lockedDelta(string $date, object $old, array $attributes): array
    {
        $snapshot = [];
        $recalculated = [];
        $delta = [];
        foreach ([
            'worked_minutes', 'base_minutes', 'above_shift_minutes', 'overtime_double_minutes',
            'overtime_triple_minutes', 'scheduled_minutes', 'weekly_cap_minutes', 'remainder_microseconds',
        ] as $field) {
            $snapshot[$field] = $old->{$field} === null ? null : (int) $old->{$field};
            $recalculated[$field] = $attributes[$field] === null ? null : (int) $attributes[$field];
            $delta[$field] = $snapshot[$field] === null || $recalculated[$field] === null
                ? null
                : $recalculated[$field] - $snapshot[$field];
        }

        return [
            'work_date' => $date,
            'snapshot' => $snapshot,
            'recalculated' => $recalculated,
            'delta' => $delta,
        ];
    }

    private function attributesDiffer(object $old, array $attributes): bool
    {
        foreach ($attributes as $name => $value) {
            if (in_array($name, ['calculated_at', 'updated_at'], true)) {
                continue;
            }
            $previous = $old->{$name};
            if ($name === 'incidents') {
                if (json_decode($previous ?? 'null', true) != json_decode($value, true)) {
                    return true;
                }
            } elseif (in_array($name, ['is_payroll_ready', 'requires_recalc'], true)) {
                if ((bool) $value !== (bool) $previous) {
                    return true;
                }
            } elseif ($value === null || $previous === null) {
                if ($value !== $previous) {
                    return true;
                }
            } elseif ((string) $value !== (string) $previous) {
                return true;
            }
        }

        return false;
    }

    private function selectPolicy(Connection $connection, CarbonImmutable $monday): ?object
    {
        $start = $monday->toDateString();
        $settings = $connection->table('tenant_attendance_settings')->where('id', 1)->first();
        $rule = $settings->transition_week_rule ?? 'week_start_date';
        if (! in_array($rule, ['week_start_date', 'strict_jan1'], true)) {
            throw new RuntimeException('The configured transition week rule is not supported.');
        }
        if ($settings !== null && ! in_array($settings->overtime_mode, ['legal_cap', 'contract_shift'], true)) {
            throw new RuntimeException('The configured overtime mode is not supported by this calculator.');
        }
        $transition = $rule === 'strict_jan1' && $monday->year !== $monday->addDays(6)->year;
        $end = $transition ? $monday->addDays(6)->toDateString() : $start;
        $policies = $connection->table('labor_law_policies')->where('is_active', true)
            ->where('effective_from', '<=', $end)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $start))
            ->orderBy('effective_from')->get();

        $atStart = $policies->filter(fn ($policy) => $policy->effective_from <= $start && ($policy->effective_to === null || $policy->effective_to >= $start))->values();
        if ($atStart->isEmpty()) {
            return null;
        }
        if ($atStart->count() !== 1) {
            throw new RuntimeException('Multiple labor policies apply on the start of the week.');
        }

        if (! $transition) {
            return $atStart->first();
        }

        $ordered = $policies->sortBy('max_weekly_hours', SORT_NUMERIC)->values();
        if ($ordered->count() > 1
            && $this->hoursToMicroseconds($ordered[0]->max_weekly_hours) === $this->hoursToMicroseconds($ordered[1]->max_weekly_hours)) {
            foreach ([
                'max_daily_diurnal_hours', 'max_daily_nocturnal_hours', 'max_daily_mixed_hours',
                'max_overtime_hours_per_day', 'max_overtime_double_hours_per_week',
                'mandatory_rest_days_per_week', 'max_overtime_days_per_week',
            ] as $field) {
                if ((float) $ordered[0]->{$field} !== (float) $ordered[1]->{$field}) {
                    throw new RuntimeException('Transition week has equally restrictive policies without a tie rule.');
                }
            }
        }

        return $ordered->first();
    }

    private function selectShift(Connection $connection, object $employee, string $date): array
    {
        $assignments = $connection->table('employee_shift_assignments')->where('employee_id', $employee->id)
            ->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->orderByRaw('CASE WHEN updated_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('updated_at')->orderByDesc('id')->get();
        $shiftId = $assignments->first()->shift_id ?? $employee->default_shift_id ?? null;

        return [
            'shift' => $shiftId === null ? null : $connection->table('shifts')->where('id', $shiftId)->first(),
            'overlap' => $assignments->count() > 1,
        ];
    }

    private function hoursToMicroseconds(string|float|int $hours): int
    {
        $parts = explode('.', (string) $hours, 2);
        $hundredths = ((int) $parts[0] * 100) + (int) str_pad(substr($parts[1] ?? '', 0, 2), 2, '0');

        return $hundredths * 36_000_000;
    }

    private function scheduledMinutes(object $shift): int
    {
        $start = CarbonImmutable::parse('2000-01-01 '.$shift->start_time, self::TIMEZONE);
        $end = CarbonImmutable::parse('2000-01-01 '.$shift->end_time, self::TIMEZONE);
        if ($shift->crosses_midnight) {
            $end = $end->addDay();
        }

        $minutes = intdiv($this->microseconds($end->toIso8601String()) - $this->microseconds($start->toIso8601String()), self::MINUTE);

        return max(0, $minutes - ($shift->is_paid_break ? 0 : (int) $shift->break_minutes));
    }
}
