<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if (! in_array($driver, ['pgsql', 'sqlite'], true)) {
            throw new LogicException('Attendance reporting requires PostgreSQL or SQLite.');
        }

        $this->makeExistingColumnsNullable();
        $this->addAttendanceColumns();
        $this->addAdjustmentColumns();
        $this->addForeignKey('attendance_days', 'branch_id', 'branches');
        $this->addForeignKey('attendance_adjustments', 'supersedes_adjustment_id', 'attendance_adjustments');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS attendance_adjustments_one_successor_idx ON attendance_adjustments (supersedes_adjustment_id)');
        $this->createTenantSettings();

        if ($driver === 'pgsql') {
            $this->addPostgresConstraints();
        } else {
            $this->addSqliteAdjustmentTriggers();
            $this->addSqliteRemainderTriggers();
            $this->addSqliteSettingsTriggers();
            $this->addSqliteLockTriggers();
        }

        DB::table('tenant_attendance_settings')->insertOrIgnore(['id' => 1]);
    }

    public function down(): void
    {
        throw new LogicException('Attendance reporting and adjustment history cannot be rolled back safely; use a forward migration.');
    }

    private function makeExistingColumnsNullable(): void
    {
        if (! $this->isNullable('attendance_days', 'policy_id')) {
            Schema::table('attendance_days', function (Blueprint $table): void {
                $table->unsignedBigInteger('policy_id')->nullable()->change();
            });
        }

        if (! $this->isNullable('attendance_adjustments', 'new_punched_at')) {
            Schema::table('attendance_adjustments', function (Blueprint $table): void {
                $table->timestampTz('new_punched_at', 6)->nullable()->change();
            });
        }
    }

    private function isNullable(string $table, string $column): bool
    {
        foreach (Schema::getColumns($table) as $definition) {
            if ($definition['name'] === $column) {
                return $definition['nullable'];
            }
        }

        throw new LogicException("Required column {$table}.{$column} does not exist.");
    }

    private function addAttendanceColumns(): void
    {
        $missing = array_flip(array_diff([
            'branch_id', 'iso_year', 'iso_week', 'weekly_cap_minutes', 'base_minutes',
            'above_shift_minutes', 'remainder_microseconds', 'is_payroll_ready', 'requires_recalc', 'incidents',
        ], Schema::getColumnListing('attendance_days')));

        if ($missing === []) {
            return;
        }

        Schema::table('attendance_days', function (Blueprint $table) use ($missing): void {
            if (isset($missing['branch_id'])) {
                $table->unsignedBigInteger('branch_id')->nullable();
            }
            if (isset($missing['iso_year'])) {
                $table->smallInteger('iso_year')->nullable();
            }
            if (isset($missing['iso_week'])) {
                $table->smallInteger('iso_week')->nullable();
            }
            if (isset($missing['weekly_cap_minutes'])) {
                $table->integer('weekly_cap_minutes')->nullable();
            }
            if (isset($missing['base_minutes'])) {
                $table->integer('base_minutes')->nullable();
            }
            if (isset($missing['above_shift_minutes'])) {
                $table->integer('above_shift_minutes')->nullable();
            }
            if (isset($missing['remainder_microseconds'])) {
                $table->integer('remainder_microseconds')->nullable();
            }
            if (isset($missing['is_payroll_ready'])) {
                $table->boolean('is_payroll_ready')->default(false);
            }
            if (isset($missing['requires_recalc'])) {
                $table->boolean('requires_recalc')->default(true);
            }
            if (isset($missing['incidents'])) {
                $table->jsonb('incidents')->nullable();
            }
        });
    }

    private function addAdjustmentColumns(): void
    {
        $missing = array_flip(array_diff([
            'work_date', 'delta_minutes', 'supersedes_adjustment_id', 'reopened_from_lock',
        ], Schema::getColumnListing('attendance_adjustments')));

        if ($missing === []) {
            return;
        }

        Schema::table('attendance_adjustments', function (Blueprint $table) use ($missing): void {
            if (isset($missing['work_date'])) {
                $table->date('work_date')->nullable();
            }
            if (isset($missing['delta_minutes'])) {
                $table->integer('delta_minutes')->nullable();
            }
            if (isset($missing['supersedes_adjustment_id'])) {
                $table->unsignedBigInteger('supersedes_adjustment_id')->nullable();
            }
            if (isset($missing['reopened_from_lock'])) {
                $table->boolean('reopened_from_lock')->default(false);
            }
        });
    }

    private function addForeignKey(string $table, string $column, string $referencedTable): void
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ($foreignKey['columns'] === [$column]
                && $foreignKey['foreign_table'] === $referencedTable
                && $foreignKey['foreign_columns'] === ['id']) {
                return;
            }
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $referencedTable): void {
            $blueprint->foreign($column)->references('id')->on($referencedTable)->restrictOnDelete();
        });
    }

    private function addPostgresConstraints(): void
    {
        DB::statement('ALTER TABLE attendance_days DROP CONSTRAINT IF EXISTS attendance_days_status_check');
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_days ADD CONSTRAINT attendance_days_status_check CHECK (
                status IN ('present', 'absent', 'rest_day', 'holiday', 'incapacity', 'vacation', 'permission', 'incomplete')
            )
            SQL);

        DB::statement('ALTER TABLE attendance_adjustments DROP CONSTRAINT IF EXISTS attendance_adjustments_kind_check');
        DB::statement('ALTER TABLE attendance_adjustments ADD CONSTRAINT attendance_adjustments_kind_check CHECK ('.$this->adjustmentCondition().') NOT VALID');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS attendance_adjustments_daily_target_unique ON attendance_adjustments (id, employee_id, work_date)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS attendance_adjustments_punch_target_unique ON attendance_adjustments (id, employee_id, punch_id)');
        DB::statement('ALTER TABLE attendance_adjustments DROP CONSTRAINT IF EXISTS attendance_adjustments_prev_daily_fk');
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_adjustments ADD CONSTRAINT attendance_adjustments_prev_daily_fk
            FOREIGN KEY (supersedes_adjustment_id, employee_id, work_date)
            REFERENCES attendance_adjustments (id, employee_id, work_date) ON DELETE RESTRICT NOT VALID
            SQL);
        DB::statement('ALTER TABLE attendance_adjustments DROP CONSTRAINT IF EXISTS attendance_adjustments_prev_punch_fk');
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_adjustments ADD CONSTRAINT attendance_adjustments_prev_punch_fk
            FOREIGN KEY (supersedes_adjustment_id, employee_id, punch_id)
            REFERENCES attendance_adjustments (id, employee_id, punch_id) ON DELETE RESTRICT NOT VALID
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_attendance_adjustment_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                RAISE EXCEPTION 'attendance adjustments are immutable; insert a superseding adjustment'
                    USING ERRCODE = '55000';
            END;
            $$
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS attendance_adjustments_immutable ON attendance_adjustments');
        DB::statement(<<<'SQL'
            CREATE TRIGGER attendance_adjustments_immutable
            BEFORE UPDATE OR DELETE ON attendance_adjustments
            FOR EACH ROW EXECUTE FUNCTION prevent_attendance_adjustment_mutation()
            SQL);
        $predecessorCondition = $this->matchingPredecessorCondition('previous.', 'NEW.');
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION validate_attendance_adjustment_predecessor()
            RETURNS trigger
            LANGUAGE plpgsql
            AS \$\$
            BEGIN
                IF NEW.supersedes_adjustment_id = NEW.id THEN
                    RAISE EXCEPTION 'adjustment cannot supersede itself' USING ERRCODE = '23514';
                END IF;
                IF NEW.supersedes_adjustment_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM attendance_adjustments previous WHERE previous.id = NEW.supersedes_adjustment_id
                ) THEN
                    RAISE EXCEPTION 'adjustment predecessor does not exist' USING ERRCODE = '23503';
                END IF;
                IF EXISTS (
                    SELECT 1 FROM attendance_adjustments previous
                    WHERE previous.id = NEW.supersedes_adjustment_id AND NOT ({$predecessorCondition})
                ) THEN
                    RAISE EXCEPTION 'adjustment predecessor has a different employee or target'
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS attendance_adjustments_predecessor ON attendance_adjustments');
        DB::statement(<<<'SQL'
            CREATE TRIGGER attendance_adjustments_predecessor
            BEFORE INSERT ON attendance_adjustments
            FOR EACH ROW EXECUTE FUNCTION validate_attendance_adjustment_predecessor()
            SQL);

        DB::statement('ALTER TABLE attendance_days DROP CONSTRAINT IF EXISTS attendance_days_remainder_check');
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_days ADD CONSTRAINT attendance_days_remainder_check CHECK (
                remainder_microseconds IS NULL OR remainder_microseconds BETWEEN -59999999 AND 59999999
            )
            SQL);

        DB::statement('ALTER TABLE tenant_attendance_settings DROP CONSTRAINT IF EXISTS tenant_attendance_settings_valid_check');
        DB::statement('ALTER TABLE tenant_attendance_settings ADD CONSTRAINT tenant_attendance_settings_valid_check CHECK ('.$this->settingsCondition().')');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_incomplete_attendance_lock()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                is_locking boolean;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    is_locking := NEW.is_locked;
                ELSE
                    is_locking := NEW.is_locked AND NOT OLD.is_locked;

                    IF OLD.is_locked AND NEW.is_locked AND (
                        (to_jsonb(NEW) - ARRAY['requires_recalc', 'incidents']) IS DISTINCT FROM
                        (to_jsonb(OLD) - ARRAY['requires_recalc', 'incidents'])
                        OR (NEW.incidents -> 'applied_limits') IS DISTINCT FROM (OLD.incidents -> 'applied_limits')
                    ) THEN
                        RAISE EXCEPTION 'locked attendance snapshot is immutable'
                            USING ERRCODE = '55000';
                    END IF;
                END IF;

                IF is_locking AND (NOT NEW.is_payroll_ready OR NEW.requires_recalc OR NEW.status = 'incomplete') THEN
                    RAISE EXCEPTION 'cannot lock incomplete attendance'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS attendance_days_lock_guard ON attendance_days');
        DB::statement(<<<'SQL'
            CREATE TRIGGER attendance_days_lock_guard
            BEFORE INSERT OR UPDATE ON attendance_days
            FOR EACH ROW EXECUTE FUNCTION prevent_incomplete_attendance_lock()
            SQL);
    }

    private function createTenantSettings(): void
    {
        if (Schema::hasTable('tenant_attendance_settings')) {
            return;
        }

        Schema::create('tenant_attendance_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('transition_week_rule', 32)->default('week_start_date');
            $table->string('overtime_mode', 32)->default('legal_cap');
        });
    }

    private function addSqliteAdjustmentTriggers(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS attendance_adjustments_kind_insert');
        DB::statement('DROP TRIGGER IF EXISTS attendance_adjustments_kind_update');
        $condition = $this->adjustmentCondition('NEW.');

        DB::statement(<<<SQL
            CREATE TRIGGER attendance_adjustments_kind_insert
            BEFORE INSERT ON attendance_adjustments
            WHEN NOT ({$condition})
            BEGIN
                SELECT RAISE(ABORT, 'invalid attendance adjustment');
            END
            SQL);

        DB::statement('DROP TRIGGER IF EXISTS attendance_adjustments_predecessor_insert');
        DB::statement('DROP TRIGGER IF EXISTS attendance_adjustments_missing_predecessor_insert');
        DB::statement(<<<'SQL'
            CREATE TRIGGER attendance_adjustments_missing_predecessor_insert
            BEFORE INSERT ON attendance_adjustments
            WHEN NEW.supersedes_adjustment_id IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM attendance_adjustments previous WHERE previous.id = NEW.supersedes_adjustment_id
            )
            BEGIN
                SELECT RAISE(ABORT, 'adjustment predecessor does not exist');
            END
            SQL);
        $predecessorCondition = $this->matchingPredecessorCondition('previous.', 'NEW.');
        DB::statement(<<<SQL
            CREATE TRIGGER attendance_adjustments_predecessor_insert
            BEFORE INSERT ON attendance_adjustments
            WHEN EXISTS (
                SELECT 1 FROM attendance_adjustments previous
                WHERE previous.id = NEW.supersedes_adjustment_id AND NOT ({$predecessorCondition})
            )
            BEGIN
                SELECT RAISE(ABORT, 'adjustment predecessor has a different employee or target');
            END
            SQL);

        foreach (['UPDATE', 'DELETE'] as $operation) {
            $name = 'attendance_adjustments_no_'.strtolower($operation);

            DB::statement(<<<SQL
                CREATE TRIGGER IF NOT EXISTS {$name}
                BEFORE {$operation} ON attendance_adjustments
                BEGIN
                    SELECT RAISE(ABORT, 'attendance adjustments are immutable; insert a superseding adjustment');
                END
                SQL);
        }
    }

    private function adjustmentCondition(string $prefix = ''): string
    {
        return "(({$prefix}work_date IS NULL AND {$prefix}delta_minutes IS NULL AND {$prefix}punch_id IS NOT NULL AND {$prefix}new_punched_at IS NOT NULL)"
            ." OR ({$prefix}work_date IS NOT NULL AND {$prefix}delta_minutes IS NOT NULL AND {$prefix}punch_id IS NULL"
            ." AND {$prefix}original_punched_at IS NULL AND {$prefix}new_punched_at IS NULL))"
            ." AND ({$prefix}supersedes_adjustment_id IS NULL OR {$prefix}supersedes_adjustment_id <> {$prefix}id)";
    }

    private function matchingPredecessorCondition(string $previous, string $next): string
    {
        return "{$previous}employee_id = {$next}employee_id AND ("
            ."({$previous}work_date IS NOT NULL AND {$next}work_date IS NOT NULL AND {$previous}work_date = {$next}work_date"
            ." AND {$previous}punch_id IS NULL AND {$next}punch_id IS NULL)"
            ." OR ({$previous}work_date IS NULL AND {$next}work_date IS NULL AND {$previous}punch_id IS NOT NULL"
            ." AND {$next}punch_id IS NOT NULL AND {$previous}punch_id = {$next}punch_id))";
    }

    private function addSqliteRemainderTriggers(): void
    {
        foreach (['INSERT', 'UPDATE'] as $operation) {
            $name = 'attendance_days_remainder_'.strtolower($operation);

            DB::statement(<<<SQL
                CREATE TRIGGER IF NOT EXISTS {$name}
                BEFORE {$operation} ON attendance_days
                WHEN NEW.remainder_microseconds IS NOT NULL AND (
                    typeof(NEW.remainder_microseconds) <> 'integer'
                    OR NEW.remainder_microseconds NOT BETWEEN -59999999 AND 59999999
                )
                BEGIN
                    SELECT RAISE(ABORT, 'invalid attendance remainder');
                END
                SQL);
        }
    }

    private function addSqliteSettingsTriggers(): void
    {
        foreach (['INSERT', 'UPDATE'] as $operation) {
            $name = 'tenant_attendance_settings_valid_'.strtolower($operation);
            $condition = $this->settingsCondition('NEW.');

            DB::statement(<<<SQL
                CREATE TRIGGER IF NOT EXISTS {$name}
                BEFORE {$operation} ON tenant_attendance_settings
                WHEN NOT ({$condition})
                BEGIN
                    SELECT RAISE(ABORT, 'invalid tenant attendance settings');
                END
                SQL);
        }
    }

    private function addSqliteLockTriggers(): void
    {
        foreach (['INSERT', 'UPDATE'] as $operation) {
            $name = 'attendance_days_lock_'.strtolower($operation);
            $transition = $operation === 'UPDATE' ? 'OLD.is_locked = 0 AND ' : '';

            DB::statement(<<<SQL
                CREATE TRIGGER IF NOT EXISTS {$name}
                BEFORE {$operation} ON attendance_days
                WHEN {$transition}NEW.is_locked = 1 AND (
                    NEW.is_payroll_ready = 0 OR NEW.requires_recalc = 1 OR NEW.status = 'incomplete'
                )
                BEGIN
                    SELECT RAISE(ABORT, 'cannot lock incomplete attendance');
                END
                SQL);
        }

        $grammar = DB::connection()->getQueryGrammar();
        $snapshotColumns = array_diff(Schema::getColumnListing('attendance_days'), ['requires_recalc', 'incidents']);
        $changedColumns = array_map(
            fn (string $column): string => 'NEW.'.$grammar->wrap($column).' IS NOT OLD.'.$grammar->wrap($column),
            $snapshotColumns,
        );
        $snapshotChanged = implode(' OR ', $changedColumns);

        DB::statement('DROP TRIGGER IF EXISTS attendance_days_locked_snapshot_update');
        DB::statement(<<<SQL
            CREATE TRIGGER attendance_days_locked_snapshot_update
            BEFORE UPDATE ON attendance_days
            WHEN OLD.is_locked = 1 AND NEW.is_locked = 1 AND (
                {$snapshotChanged}
                OR CASE
                    WHEN NEW.incidents IS OLD.incidents THEN 0
                    WHEN (OLD.incidents IS NOT NULL AND NOT json_valid(OLD.incidents))
                        OR (NEW.incidents IS NOT NULL AND NOT json_valid(NEW.incidents)) THEN 1
                    WHEN json_type(NEW.incidents, '$.applied_limits') IS NOT json_type(OLD.incidents, '$.applied_limits') THEN 1
                    WHEN json_extract(NEW.incidents, '$.applied_limits') IS NOT json_extract(OLD.incidents, '$.applied_limits') THEN 1
                    ELSE 0
                END
            )
            BEGIN
                SELECT RAISE(ABORT, 'locked attendance snapshot is immutable');
            END
            SQL);
    }

    private function settingsCondition(string $prefix = ''): string
    {
        return "{$prefix}id = 1"
            ." AND {$prefix}transition_week_rule IN ('week_start_date', 'strict_jan1')"
            ." AND {$prefix}overtime_mode IN ('legal_cap', 'contract_shift')";
    }
};
