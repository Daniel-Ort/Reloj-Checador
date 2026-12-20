<?php

namespace App\Http\Controllers;

use App\Services\WeeklyAttendanceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TenantAttendanceAdjustmentController extends Controller
{
    public function store(Request $request, WeeklyAttendanceCalculator $calculator): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:tenant.employees,id'],
            'punch_id' => ['nullable', 'integer', 'exists:tenant.punches,id', 'required_with:new_punched_at', 'prohibits:work_date,delta_minutes'],
            'new_punched_at' => ['nullable', 'required_with:punch_id', 'date',
                'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/'],
            'work_date' => ['nullable', 'required_without:punch_id', 'date_format:Y-m-d'],
            'delta_minutes' => ['nullable', 'required_without:punch_id', 'integer'],
            'supersedes_adjustment_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
            'reopen_locked' => ['sometimes', 'boolean'],
        ]);
        $tenantId = (int) $request->attributes->get('tenant')->id;
        $reopenLocked = (bool) ($validated['reopen_locked'] ?? false);

        if ($reopenLocked) {
            $canReopen = DB::connection()->table('tenant_users')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $request->user()->id)
                ->where('can_reopen_locked_days', true)
                ->exists();
            abort_unless($canReopen, 403);
        }

        $connection = DB::connection('tenant');
        $adjustmentId = $connection->transaction(function () use ($connection, $calculator, $validated, $request, $reopenLocked): int {
            $employee = $connection->table('employees')->where('id', $validated['employee_id'])->lockForUpdate()->first();
            abort_if($employee === null, 404);
            $punchId = $validated['punch_id'] ?? null;
            $originalPunchedAt = null;

            if ($punchId !== null) {
                $punch = $connection->table('punches')->where('id', $punchId)->where('employee_id', $employee->id)->first();
                if ($punch === null) {
                    throw ValidationException::withMessages(['punch_id' => 'La checada no pertenece al empleado seleccionado.']);
                }
                $originalPunchedAt = $punch->punched_at;
            }

            if (isset($validated['supersedes_adjustment_id'])) {
                $previous = $connection->table('attendance_adjustments')
                    ->where('id', $validated['supersedes_adjustment_id'])
                    ->where('employee_id', $employee->id)
                    ->lockForUpdate()
                    ->first();
                $alreadyReplaced = $previous !== null && $connection->table('attendance_adjustments')
                    ->where('supersedes_adjustment_id', $previous->id)->exists();

                if ($previous === null || $alreadyReplaced
                    || (string) $previous->punch_id !== (string) $punchId
                    || (string) $previous->work_date !== (string) ($validated['work_date'] ?? null)) {
                    throw ValidationException::withMessages(['supersedes_adjustment_id' => 'El ajuste anterior no corresponde a esta jornada o ya fue reemplazado.']);
                }
            }

            $id = (int) $connection->table('attendance_adjustments')->insertGetId([
                'employee_id' => $employee->id,
                'adjusted_by_user_id' => $request->user()->id,
                'punch_id' => $punchId,
                'original_punched_at' => $originalPunchedAt,
                'new_punched_at' => $punchId === null ? null : CarbonImmutable::parse($validated['new_punched_at'])->utc()->format('Y-m-d H:i:s.uP'),
                'work_date' => $validated['work_date'] ?? null,
                'delta_minutes' => $validated['delta_minutes'] ?? null,
                'supersedes_adjustment_id' => $validated['supersedes_adjustment_id'] ?? null,
                'reason' => $validated['reason'],
                'reopened_from_lock' => $reopenLocked,
                'created_at' => now('UTC')->format('Y-m-d H:i:s.uP'),
            ]);

            $dates = $calculator->affectedWorkDatesForAdjustment($connection, (int) $employee->id, $id);
            $lockedDays = $connection->table('attendance_days')->where('employee_id', $employee->id)
                ->whereIn('work_date', $dates)->where('is_locked', true)->lockForUpdate()->get(['id']);

            abort_if($lockedDays->isNotEmpty() && ! $reopenLocked, 409, 'La jornada está cerrada y requiere reapertura autorizada.');
            if ($lockedDays->isEmpty() && $reopenLocked) {
                throw ValidationException::withMessages(['reopen_locked' => 'El ajuste no afecta una jornada cerrada.']);
            }

            if ($lockedDays->isNotEmpty()) {
                $connection->table('attendance_days')->whereIn('id', $lockedDays->pluck('id'))
                    ->update(['is_locked' => false, 'requires_recalc' => true]);
            }

            $calculator->recalculateForAdjustment($connection, (int) $employee->id, $id);

            if ($lockedDays->isNotEmpty()) {
                $connection->table('attendance_days')->whereIn('id', $lockedDays->pluck('id'))
                    ->update(['requires_recalc' => true]);
            }

            return $id;
        });

        return response()->json(['id' => $adjustmentId], 201);
    }
}
