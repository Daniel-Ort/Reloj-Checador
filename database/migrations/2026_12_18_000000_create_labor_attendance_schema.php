<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('labor_law_policies')) {
            Schema::create('labor_law_policies', function (Blueprint $table) {
                $table->id();
                $table->string('code', 64)->unique();
                $table->string('name');
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->decimal('max_weekly_hours', 6, 2);
                $table->decimal('max_daily_diurnal_hours', 6, 2);
                $table->decimal('max_daily_nocturnal_hours', 6, 2);
                $table->decimal('max_daily_mixed_hours', 6, 2);
                $table->smallInteger('mandatory_rest_days_per_week');
                $table->decimal('max_overtime_hours_per_day', 6, 2);
                $table->smallInteger('max_overtime_days_per_week');
                $table->decimal('max_overtime_double_hours_per_week', 6, 2);
                $table->text('notes')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();
                $table->index(['is_active', 'effective_from', 'effective_to'], 'labor_policy_effective_idx');
            });
        }

        if (! Schema::hasTable('shifts')) {
            Schema::create('shifts', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('type', 16);
                $table->time('start_time');
                $table->time('end_time');
                $table->boolean('crosses_midnight')->default(false);
                $table->integer('break_minutes')->default(0);
                $table->boolean('is_paid_break')->default(false);
                $table->integer('grace_minutes_in')->default(0);
                $table->integer('grace_minutes_out')->default(0);
                $table->timestampsTz();
                $table->index(['type', 'name'], 'shifts_type_name_idx');
            });
        }

        if (! Schema::hasTable('employee_shift_assignments')) {
            Schema::create('employee_shift_assignments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('employee_id');
                $table->foreignId('shift_id')->constrained('shifts')->restrictOnDelete();
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->jsonb('work_days_mask')->default('{}');
                $table->timestampsTz();
                $table->index(['employee_id', 'effective_from', 'effective_to'], 'employee_shift_effective_idx');
            });
        }

        if (! Schema::hasTable('punches')) {
            Schema::create('punches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('device_id')->nullable();
                $table->unsignedBigInteger('employee_id');
                $table->timestampTz('punched_at', 6);
                $table->string('direction', 16);
                $table->string('source', 16);
                $table->jsonb('raw_payload')->nullable();
                $table->string('deduplication_key', 160)->unique();
                $table->timestampTz('created_at', 6)->useCurrent();
                $table->index(['employee_id', 'punched_at'], 'punches_employee_time_idx');
                $table->index(['device_id', 'employee_id', 'punched_at'], 'punches_device_employee_time_idx');
            });
        }

        if (! Schema::hasTable('attendance_adjustments')) {
            Schema::create('attendance_adjustments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('punch_id')->nullable()->constrained('punches')->restrictOnDelete();
                $table->unsignedBigInteger('employee_id');
                $table->unsignedBigInteger('adjusted_by_user_id');
                $table->timestampTz('original_punched_at', 6)->nullable();
                $table->timestampTz('new_punched_at', 6);
                $table->text('reason');
                $table->timestampTz('created_at', 6)->useCurrent();
                $table->index(['employee_id', 'created_at'], 'attendance_adjustments_employee_created_idx');
            });
        }

        if (! Schema::hasTable('attendance_days')) {
            Schema::create('attendance_days', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('employee_id');
                $table->date('work_date');
                $table->foreignId('shift_id')->nullable()->constrained('shifts')->restrictOnDelete();
                $table->foreignId('policy_id')->constrained('labor_law_policies')->restrictOnDelete();
                $table->string('timezone', 64);
                $table->integer('scheduled_minutes')->default(0);
                $table->integer('worked_minutes')->default(0);
                $table->integer('late_minutes')->default(0);
                $table->integer('early_leave_minutes')->default(0);
                $table->integer('overtime_double_minutes')->default(0);
                $table->integer('overtime_triple_minutes')->default(0);
                $table->string('status', 16);
                $table->boolean('is_locked')->default(false);
                $table->timestampTz('calculated_at', 6)->nullable();
                $table->timestampsTz();
                $table->unique(['employee_id', 'work_date'], 'attendance_days_employee_date_unique');
                $table->index(['work_date', 'status'], 'attendance_days_date_status_idx');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            $this->addPostgresConstraints();
            $this->createPostgresPunchImmutabilityTrigger();
        } elseif (DB::getDriverName() === 'sqlite') {
            $this->createSqlitePunchImmutabilityTriggers();
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS punches_immutable ON punches');
            DB::statement('DROP FUNCTION IF EXISTS prevent_punch_mutation()');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS punches_no_update');
            DB::statement('DROP TRIGGER IF EXISTS punches_no_delete');
        }

        Schema::dropIfExists('attendance_days');
        Schema::dropIfExists('attendance_adjustments');
        Schema::dropIfExists('punches');
        Schema::dropIfExists('employee_shift_assignments');
        Schema::dropIfExists('shifts');
        Schema::dropIfExists('labor_law_policies');
    }

    private function addPostgresConstraints(): void
    {
        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'labor_law_policies_dates_check' AND conrelid = 'labor_law_policies'::regclass) THEN
                    ALTER TABLE labor_law_policies ADD CONSTRAINT labor_law_policies_dates_check CHECK (effective_to IS NULL OR effective_to >= effective_from);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'labor_law_policies_limits_nonnegative_check' AND conrelid = 'labor_law_policies'::regclass) THEN
                    ALTER TABLE labor_law_policies ADD CONSTRAINT labor_law_policies_limits_nonnegative_check CHECK (
                        max_weekly_hours >= 0 AND max_daily_diurnal_hours >= 0 AND max_daily_nocturnal_hours >= 0 AND
                        max_daily_mixed_hours >= 0 AND mandatory_rest_days_per_week >= 0 AND max_overtime_hours_per_day >= 0 AND
                        max_overtime_days_per_week >= 0 AND max_overtime_double_hours_per_week >= 0
                    );
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'labor_law_policies_effective_range_excl' AND conrelid = 'labor_law_policies'::regclass) THEN
                    ALTER TABLE labor_law_policies ADD CONSTRAINT labor_law_policies_effective_range_excl
                    EXCLUDE USING gist (daterange(effective_from, COALESCE(effective_to, 'infinity'::date), '[]') WITH &&);
                END IF;
            END $$;
            SQL);

        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'shifts_type_check' AND conrelid = 'shifts'::regclass) THEN
                    ALTER TABLE shifts ADD CONSTRAINT shifts_type_check CHECK (type IN ('diurna', 'nocturna', 'mixta', 'rotativa', 'quebrada'));
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'shifts_minutes_nonnegative_check' AND conrelid = 'shifts'::regclass) THEN
                    ALTER TABLE shifts ADD CONSTRAINT shifts_minutes_nonnegative_check CHECK (break_minutes >= 0 AND grace_minutes_in >= 0 AND grace_minutes_out >= 0);
                END IF;
            END $$;
            SQL);

        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'employee_shift_assignments_dates_check' AND conrelid = 'employee_shift_assignments'::regclass) THEN
                    ALTER TABLE employee_shift_assignments ADD CONSTRAINT employee_shift_assignments_dates_check CHECK (effective_to IS NULL OR effective_to >= effective_from);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'employee_shift_assignments_work_days_object_check' AND conrelid = 'employee_shift_assignments'::regclass) THEN
                    ALTER TABLE employee_shift_assignments ADD CONSTRAINT employee_shift_assignments_work_days_object_check CHECK (jsonb_typeof(work_days_mask) = 'object');
                END IF;
            END $$;
            SQL);

        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'punches_direction_check' AND conrelid = 'punches'::regclass) THEN
                    ALTER TABLE punches ADD CONSTRAINT punches_direction_check CHECK (direction IN ('in', 'out', 'break_in', 'break_out', 'auto'));
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'punches_source_check' AND conrelid = 'punches'::regclass) THEN
                    ALTER TABLE punches ADD CONSTRAINT punches_source_check CHECK (source IN ('biometric', 'web', 'mobile', 'manual'));
                END IF;
            END $$;
            SQL);

        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'attendance_days_minutes_nonnegative_check' AND conrelid = 'attendance_days'::regclass) THEN
                    ALTER TABLE attendance_days ADD CONSTRAINT attendance_days_minutes_nonnegative_check CHECK (
                        scheduled_minutes >= 0 AND worked_minutes >= 0 AND late_minutes >= 0 AND early_leave_minutes >= 0 AND
                        overtime_double_minutes >= 0 AND overtime_triple_minutes >= 0
                    );
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'attendance_days_status_check' AND conrelid = 'attendance_days'::regclass) THEN
                    ALTER TABLE attendance_days ADD CONSTRAINT attendance_days_status_check CHECK (
                        status IN ('present', 'absent', 'rest_day', 'holiday', 'incapacity', 'vacation', 'permission')
                    );
                END IF;
            END $$;
            SQL);
    }

    private function createPostgresPunchImmutabilityTrigger(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_punch_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                RAISE EXCEPTION 'punches are immutable; record a correction in attendance_adjustments'
                    USING ERRCODE = '55000';
            END;
            $$;
            SQL);

        DB::statement('DROP TRIGGER IF EXISTS punches_immutable ON punches');
        DB::statement(<<<'SQL'
            CREATE TRIGGER punches_immutable
            BEFORE UPDATE OR DELETE ON punches
            FOR EACH ROW EXECUTE FUNCTION prevent_punch_mutation()
            SQL);
    }

    private function createSqlitePunchImmutabilityTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE TRIGGER IF NOT EXISTS punches_no_update
            BEFORE UPDATE ON punches
            BEGIN
                SELECT RAISE(ABORT, 'punches are immutable; record a correction in attendance_adjustments');
            END
            SQL);

        DB::statement(<<<'SQL'
            CREATE TRIGGER IF NOT EXISTS punches_no_delete
            BEFORE DELETE ON punches
            BEGIN
                SELECT RAISE(ABORT, 'punches are immutable; record a correction in attendance_adjustments');
            END
            SQL);
    }
};