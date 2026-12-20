<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_recalculation_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('punch_id')->unique()->constrained('punches')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->string('last_error_class')->nullable();
            $table->timestampTz('last_attempt_at', 6)->nullable();
            $table->timestampTz('completed_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->index(['status', 'created_at'], 'attendance_recalc_status_created_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE FUNCTION prevent_lock_with_pending_attendance_recalculation()
                RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF NEW.is_locked AND (TG_OP = 'INSERT' OR NOT OLD.is_locked) THEN
                        PERFORM 1 FROM employees WHERE id = NEW.employee_id FOR UPDATE;
                        IF EXISTS (
                            SELECT 1 FROM attendance_recalculation_requests
                            WHERE employee_id = NEW.employee_id AND status IN ('pending', 'failed')
                        ) THEN
                            RAISE EXCEPTION 'cannot lock attendance with pending recalculations' USING ERRCODE = '23514';
                        END IF;
                    END IF;
                    RETURN NEW;
                END;
                $$
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER attendance_pending_recalculation_lock_guard
                BEFORE INSERT OR UPDATE ON attendance_days
                FOR EACH ROW EXECUTE FUNCTION prevent_lock_with_pending_attendance_recalculation()
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $operation) {
                $transition = $operation === 'UPDATE' ? 'OLD.is_locked = 0 AND ' : '';
                $name = 'attendance_pending_recalculation_lock_'.strtolower($operation);
                DB::statement(<<<SQL
                    CREATE TRIGGER {$name}
                    BEFORE {$operation} ON attendance_days
                    WHEN {$transition}NEW.is_locked = 1 AND EXISTS (
                        SELECT 1 FROM attendance_recalculation_requests
                        WHERE employee_id = NEW.employee_id AND status IN ('pending', 'failed')
                    )
                    BEGIN
                        SELECT RAISE(ABORT, 'cannot lock attendance with pending recalculations');
                    END
                    SQL);
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('Attendance recalculation requests are operational data; use a forward migration.');
    }
};
