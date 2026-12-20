<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegistrarChecadaRequest;
use App\Services\AttendanceRecalculationOutbox;
use App\Services\TenantTimezone;
use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

class TenantKioskPunchController extends Controller
{
    public function store(
        RegistrarChecadaRequest $request,
        TenantTimezone $tenantTimezone,
        AttendanceRecalculationOutbox $recalculationOutbox,
    ): JsonResponse {
        $validated = $request->validated();
        $tenant = $request->attributes->get('tenant');
        $tenantTimezoneValue = $tenant->timezone ?? null;
        $employeeCode = $validated['employee_code'];
        $pin = $validated['pin'];
        $clientEventId = Str::lower($validated['client_event_id']);
        $tenantConnection = DB::connection('tenant');
        $employee = $tenantConnection->table('employees')
            ->where('employee_code', $employeeCode)
            ->where('is_active', true)
            ->first();

        if (! $this->matchesPin($employee, $pin)) {
            return $this->invalidCredentials();
        }

        $existingPunch = $tenantConnection->table('punches')
            ->where('client_event_id', $clientEventId)
            ->first();

        if ($existingPunch !== null) {
            if ((int) $existingPunch->employee_id !== (int) $employee->id) {
                return $this->invalidCredentials();
            }

            return $this->punchResponse(
                $employee,
                $existingPunch,
                $this->resolveBranchTimezone($tenantConnection, $tenantTimezone, $tenantTimezoneValue, $existingPunch->branch_id ?? null),
                true,
                200,
                $tenantConnection,
                $recalculationOutbox,
            );
        }

        try {
            $result = $tenantConnection->transaction(function () use (
                $tenantConnection,
                $employee,
                $pin,
                $clientEventId,
                $request,
                $tenantTimezone,
                $tenantTimezoneValue,
                $recalculationOutbox,
            ): ?array {
                $lockedEmployee = $tenantConnection->table('employees')
                    ->where('id', $employee->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if (! $this->matchesPin($lockedEmployee, $pin)) {
                    return null;
                }

                $existingPunch = $tenantConnection->table('punches')
                    ->where('client_event_id', $clientEventId)
                    ->first();

                if ($existingPunch !== null) {
                    if ((int) $existingPunch->employee_id !== (int) $lockedEmployee->id) {
                        return null;
                    }

                    return [
                        'punch' => $existingPunch,
                        'idempotent' => true,
                        'timezone' => $this->resolveBranchTimezone(
                            $tenantConnection,
                            $tenantTimezone,
                            $tenantTimezoneValue,
                            $existingPunch->branch_id ?? null,
                        ),
                    ];
                }

                $punchedAt = now('UTC');
                $lastDirection = $tenantConnection->table('punches')
                    ->where('employee_id', $lockedEmployee->id)
                    ->whereIn('direction', ['in', 'out'])
                    ->orderByDesc('punched_at')
                    ->orderByDesc('id')
                    ->value('direction');
                $direction = $lastDirection === 'in' ? 'out' : 'in';
                $timestamp = $punchedAt->format('Y-m-d H:i:s.uP');
                $branchId = $lockedEmployee->branch_id ?? null;
                $timezone = $this->resolveBranchTimezone(
                    $tenantConnection,
                    $tenantTimezone,
                    $tenantTimezoneValue,
                    $branchId,
                );
                $punchId = $tenantConnection->table('punches')->insertGetId([
                    'employee_id' => $lockedEmployee->id,
                    'branch_id' => $branchId,
                    'punched_at' => $timestamp,
                    'direction' => $direction,
                    'source' => 'web',
                    'deduplication_key' => 'kiosk:'.$clientEventId,
                    'client_event_id' => $clientEventId,
                    'recorded_by_user_id' => $request->user()->id,
                    'source_channel' => 'web_kiosk_pin',
                    'created_at' => $timestamp,
                ]);

                $recalculationOutbox->enqueue($tenantConnection, (int) $lockedEmployee->id, (int) $punchId);

                return [
                    'punch' => $tenantConnection->table('punches')->where('id', $punchId)->first(),
                    'idempotent' => false,
                    'timezone' => $timezone,
                ];
            });
        } catch (QueryException $exception) {
            $existingPunch = $tenantConnection->table('punches')
                ->where('client_event_id', $clientEventId)
                ->first();

            if ($existingPunch === null) {
                throw $exception;
            }

            if ((int) $existingPunch->employee_id !== (int) $employee->id) {
                return $this->invalidCredentials();
            }

            return $this->punchResponse(
                $employee,
                $existingPunch,
                $this->resolveBranchTimezone($tenantConnection, $tenantTimezone, $tenantTimezoneValue, $existingPunch->branch_id ?? null),
                true,
                200,
                $tenantConnection,
                $recalculationOutbox,
            );
        }

        if ($result === null) {
            return $this->invalidCredentials();
        }

        $status = $result['idempotent'] ? 200 : 201;

        return $this->punchResponse(
            $employee, $result['punch'], $result['timezone'], $result['idempotent'], $status,
            $tenantConnection, $recalculationOutbox,
        );
    }

    private function resolveBranchTimezone(
        Connection $tenantConnection,
        TenantTimezone $tenantTimezone,
        ?string $tenantTimezoneValue,
        mixed $branchId
    ): string {
        $branchTimezone = $branchId === null
            ? null
            : $tenantConnection->table('branches')->where('id', $branchId)->value('timezone');

        return $tenantTimezone->resolve(is_string($branchTimezone) ? $branchTimezone : null, $tenantTimezoneValue);
    }

    private function matchesPin(?object $employee, string $pin): bool
    {
        return $employee !== null
            && is_string($employee->pin_hash)
            && $employee->pin_hash !== ''
            && Hash::check($pin, $employee->pin_hash);
    }

    private function invalidCredentials(): JsonResponse
    {
        return response()->json([
            'message' => 'Número de empleado o PIN inválido.',
        ], 422);
    }

    private function punchResponse(
        object $employee,
        object $punch,
        string $timezone,
        bool $idempotent,
        int $status,
        Connection $tenantConnection,
        AttendanceRecalculationOutbox $recalculationOutbox,
    ): JsonResponse {
        $punchedAt = Carbon::parse($punch->punched_at)->utc();
        $direction = (string) $punch->direction;
        try {
            $recalculationOutbox->ensureForPunch($tenantConnection, (int) $employee->id, (int) $punch->id);
            $recalculation = $recalculationOutbox->process($tenantConnection, (int) $employee->id, (int) $punch->id);
        } catch (Throwable $exception) {
            report($exception);
            $recalculation = ['status' => 'unknown', 'error_code' => 'recalculation_status_unavailable'];
        }

        $message = match ($recalculation['status']) {
            'completed' => 'Checada registrada correctamente.',
            'pending' => 'Checada registrada. El cálculo de asistencia está pendiente.',
            'failed' => 'Checada registrada. El cálculo de asistencia requiere revisión.',
            default => 'Checada registrada. No se pudo verificar el estado del cálculo.',
        };

        return response()->json([
            'message' => $message,
            'punch' => [
                'employee' => [
                    'employee_code' => $employee->employee_code,
                    'name' => $employee->name,
                ],
                'direction' => $direction,
                'direction_label' => $direction === 'in' ? 'Entrada' : 'Salida',
                'punched_at' => $punchedAt->format('Y-m-d\TH:i:s.uP'),
                'punched_at_local' => $punchedAt->copy()->setTimezone($timezone)->format('Y-m-d H:i:s'),
                'timezone' => $timezone,
                'idempotent' => $idempotent,
            ],
            'recalculation' => $recalculation,
        ], $status);
    }
}
