<?php

namespace App\Services;

use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

class AttendanceRecalculationOutbox
{
    public function __construct(private WeeklyAttendanceCalculator $calculator) {}

    public function enqueue(Connection $connection, int $employeeId, int $punchId): void
    {
        if ($connection->transactionLevel() === 0) {
            throw new RuntimeException('An active tenant transaction is required to enqueue recalculation.');
        }

        $punchExists = $connection->table('punches')->where('id', $punchId)
            ->where('employee_id', $employeeId)->exists();
        if (! $punchExists) {
            throw new RuntimeException('Punch does not belong to employee.');
        }

        $connection->table('attendance_recalculation_requests')->insertOrIgnore([
            'punch_id' => $punchId,
            'employee_id' => $employeeId,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function ensureForPunch(Connection $connection, int $employeeId, int $punchId): void
    {
        $connection->transaction(function () use ($connection, $employeeId, $punchId): void {
            $employee = $connection->table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            if ($employee === null) {
                throw new RuntimeException('Employee does not exist in this tenant.');
            }

            $this->enqueue($connection, $employeeId, $punchId);
        });
    }

    /**
     * @return array{status: string, error_code: ?string}
     */
    public function process(Connection $connection, int $employeeId, int $punchId): array
    {
        return $connection->transaction(function () use ($connection, $employeeId, $punchId): array {
            $employee = $connection->table('employees')->where('id', $employeeId)->lockForUpdate()->first();
            $request = $connection->table('attendance_recalculation_requests')
                ->where('punch_id', $punchId)->where('employee_id', $employeeId)->lockForUpdate()->first();
            if ($employee === null || $request === null) {
                throw new RuntimeException('Recalculation request does not belong to employee.');
            }
            if ($request->status === 'completed') {
                return ['status' => 'completed', 'error_code' => null];
            }

            $errorCode = null;
            $errorClass = null;
            $status = 'completed';
            try {
                $connection->transaction(fn () => $this->calculator->recalculateForPunch($connection, $employeeId, $punchId));
            } catch (Throwable $exception) {
                report($exception);
                $errorCode = $exception instanceof AttendanceRecalculationException
                    ? $exception->errorCode
                    : 'calculation_failed';
                $errorClass = $exception::class;
                $status = 'failed';
            }

            $connection->table('attendance_recalculation_requests')->where('id', $request->id)->update([
                'status' => $status,
                'attempts' => (int) $request->attempts + 1,
                'last_error_code' => $errorCode,
                'last_error_class' => $errorClass,
                'last_attempt_at' => now(),
                'completed_at' => $status === 'completed' ? now() : null,
                'updated_at' => now(),
            ]);

            return ['status' => $status, 'error_code' => $errorCode];
        });
    }
}
