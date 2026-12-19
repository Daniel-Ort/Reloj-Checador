<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->createOrExtendBranches();
        $this->createOrExtendEmployees();
        $this->backfillLegacyEmployees();
        $this->extendPunches();
        $this->createIndexes();

        if (DB::getDriverName() === 'pgsql') {
            $this->addPostgresConstraints();
        } elseif (DB::getDriverName() === 'sqlite') {
            $this->addSqliteConstraints();
            $this->createSqlitePunchImmutabilityTriggers();
        }
    }

    public function down(): void
    {
        throw new LogicException('Branch and workforce data is operational; use a forward migration instead of rolling it back.');
    }

    private function createOrExtendBranches(): void
    {
        if (! Schema::hasTable('branches')) {
            Schema::create('branches', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 64)->unique();
                $table->string('name');
                $table->string('timezone', 64)->nullable();
                $table->text('address')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();
            });

            return;
        }

        if (! Schema::hasColumn('branches', 'code')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->string('code', 64)->nullable();
            });

            foreach (DB::table('branches')->whereNull('code')->orderBy('id')->get(['id']) as $branch) {
                DB::table('branches')->where('id', $branch->id)->update([
                    'code' => 'LEGACY-'.$branch->id,
                ]);
            }

            Schema::table('branches', function (Blueprint $table): void {
                $table->string('code', 64)->nullable(false)->change();
            });
        }

        if (! Schema::hasColumn('branches', 'name')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->string('name')->nullable();
            });

            foreach (DB::table('branches')->whereNull('name')->orderBy('id')->get(['id']) as $branch) {
                DB::table('branches')->where('id', $branch->id)->update([
                    'name' => 'Sucursal '.$branch->id,
                ]);
            }

            Schema::table('branches', function (Blueprint $table): void {
                $table->string('name')->nullable(false)->change();
            });
        }

        if (! Schema::hasColumn('branches', 'timezone')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->string('timezone', 64)->nullable();
            });
        }

        if (! Schema::hasColumn('branches', 'address')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->text('address')->nullable();
            });
        }

        if (! Schema::hasColumn('branches', 'is_active')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->boolean('is_active')->default(true);
            });
        }

        foreach (DB::table('branches')->whereNull('code')->orderBy('id')->get(['id']) as $branch) {
            DB::table('branches')->where('id', $branch->id)->update([
                'code' => 'LEGACY-'.$branch->id,
            ]);
        }

        foreach (DB::table('branches')->whereNull('name')->orderBy('id')->get(['id']) as $branch) {
            DB::table('branches')->where('id', $branch->id)->update([
                'name' => 'Sucursal '.$branch->id,
            ]);
        }

        DB::table('branches')->whereNull('is_active')->update(['is_active' => true]);
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('code', 64)->nullable(false)->change();
            $table->string('name')->nullable(false)->change();
            $table->boolean('is_active')->default(true)->nullable(false)->change();
        });

        if (! Schema::hasColumn('branches', 'created_at') || ! Schema::hasColumn('branches', 'updated_at')) {
            Schema::table('branches', function (Blueprint $table): void {
                if (! Schema::hasColumn('branches', 'created_at')) {
                    $table->timestampTz('created_at')->nullable();
                }

                if (! Schema::hasColumn('branches', 'updated_at')) {
                    $table->timestampTz('updated_at')->nullable();
                }
            });
        }
    }

    private function createOrExtendEmployees(): void
    {
        if (! Schema::hasTable('employees')) {
            Schema::create('employees', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->string('employee_code', 64)->unique();
                $table->string('name');
                $table->string('pin_hash')->nullable();
                $table->string('email')->nullable();
                $table->string('phone', 32)->nullable();
                $table->date('hired_at')->nullable();
                if (Schema::hasTable('shifts')) {
                    $table->unsignedBigInteger('default_shift_id')->nullable();
                }
                if (Schema::hasTable('labor_law_policies')) {
                    $table->unsignedBigInteger('policy_id')->nullable();
                }
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();
            });
        } else {
            $this->addEmployeeColumn('branch_id', fn (Blueprint $table) => $table->unsignedBigInteger('branch_id')->nullable());
            $this->addEmployeeColumn('employee_code', fn (Blueprint $table) => $table->string('employee_code', 64)->nullable());
            $this->addEmployeeColumn('name', fn (Blueprint $table) => $table->string('name')->nullable());
            $this->addEmployeeColumn('pin_hash', fn (Blueprint $table) => $table->string('pin_hash')->nullable());
            $this->addEmployeeColumn('email', fn (Blueprint $table) => $table->string('email')->nullable());
            $this->addEmployeeColumn('phone', fn (Blueprint $table) => $table->string('phone', 32)->nullable());
            $this->addEmployeeColumn('hired_at', fn (Blueprint $table) => $table->date('hired_at')->nullable());
            $this->addEmployeeColumn('is_active', fn (Blueprint $table) => $table->boolean('is_active')->default(true));

            if (Schema::hasTable('shifts')) {
                $this->addEmployeeColumn('default_shift_id', fn (Blueprint $table) => $table->unsignedBigInteger('default_shift_id')->nullable());
            }

            if (Schema::hasTable('labor_law_policies')) {
                $this->addEmployeeColumn('policy_id', fn (Blueprint $table) => $table->unsignedBigInteger('policy_id')->nullable());
            }

            if (! Schema::hasColumn('employees', 'created_at') || ! Schema::hasColumn('employees', 'updated_at')) {
                Schema::table('employees', function (Blueprint $table): void {
                    if (! Schema::hasColumn('employees', 'created_at')) {
                        $table->timestampTz('created_at')->nullable();
                    }

                    if (! Schema::hasColumn('employees', 'updated_at')) {
                        $table->timestampTz('updated_at')->nullable();
                    }
                });
            }
        }

        foreach (DB::table('employees')->whereNull('employee_code')->orderBy('id')->get(['id']) as $employee) {
            DB::table('employees')->where('id', $employee->id)->update([
                'employee_code' => 'LEGACY-'.$employee->id,
            ]);
        }

        foreach (DB::table('employees')->whereNull('name')->orderBy('id')->get(['id']) as $employee) {
            DB::table('employees')->where('id', $employee->id)->update([
                'name' => 'Empleado '.$employee->id,
            ]);
        }

        if (Schema::hasColumn('employees', 'employee_code')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->string('employee_code', 64)->nullable(false)->change();
            });
        }

        if (Schema::hasColumn('employees', 'name')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->string('name')->nullable(false)->change();
            });
        }

        DB::table('employees')->whereNull('is_active')->update(['is_active' => true]);
        Schema::table('employees', function (Blueprint $table): void {
            $table->boolean('is_active')->default(true)->nullable(false)->change();
        });
    }

    private function addEmployeeColumn(string $column, callable $definition): void
    {
        if (! Schema::hasColumn('employees', $column)) {
            Schema::table('employees', $definition);
        }
    }

    private function backfillLegacyEmployees(): void
    {
        if (! DB::table('employees')->whereNull('branch_id')->exists()) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->unsignedBigInteger('branch_id')->nullable(false)->change();
            });

            return;
        }

        $branchId = DB::table('branches')->where('code', 'SUC-LEGACY')->value('id');

        if ($branchId === null) {
            $branchId = DB::table('branches')->insertGetId([
                'code' => 'SUC-LEGACY',
                'name' => 'Sucursal histórica',
                'timezone' => null,
                'address' => null,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('employees')->whereNull('branch_id')->update([
            'branch_id' => $branchId,
        ]);

        Schema::table('employees', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id')->nullable(false)->change();
        });
    }

    private function extendPunches(): void
    {
        if (! Schema::hasColumn('punches', 'employee_id')) {
            Schema::table('punches', function (Blueprint $table): void {
                $table->unsignedBigInteger('employee_id')->nullable();
            });
        }

        if (! Schema::hasColumn('punches', 'branch_id')) {
            Schema::table('punches', function (Blueprint $table): void {
                $table->unsignedBigInteger('branch_id')->nullable();
            });
        }
    }

    private function createIndexes(): void
    {
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS branches_code_unique ON branches (code)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS employees_employee_code_unique ON employees (employee_code)');
        DB::statement('CREATE INDEX IF NOT EXISTS employees_branch_active_idx ON employees (branch_id, is_active)');
        DB::statement('CREATE INDEX IF NOT EXISTS punches_branch_time_idx ON punches (branch_id, punched_at)');
    }

    private function addPostgresConstraints(): void
    {
        $this->addPostgresForeignKey('employees', 'branch_id', 'branches', 'employees_branch_id_foreign');
        $this->addPostgresForeignKey('punches', 'employee_id', 'employees', 'punches_employee_id_foreign');
        $this->addPostgresForeignKey('punches', 'branch_id', 'branches', 'punches_branch_id_foreign');

        if (Schema::hasColumn('employees', 'default_shift_id') && Schema::hasTable('shifts')) {
            $this->addPostgresForeignKey('employees', 'default_shift_id', 'shifts', 'employees_default_shift_id_foreign');
        }

        if (Schema::hasColumn('employees', 'policy_id') && Schema::hasTable('labor_law_policies')) {
            $this->addPostgresForeignKey('employees', 'policy_id', 'labor_law_policies', 'employees_policy_id_foreign');
        }
    }

    private function addSqliteConstraints(): void
    {
        $this->addSqliteForeignKey('employees', 'branch_id', 'branches', 'employees_branch_id_foreign');
        $this->addSqliteForeignKey('punches', 'employee_id', 'employees', 'punches_employee_id_foreign');
        $this->addSqliteForeignKey('punches', 'branch_id', 'branches', 'punches_branch_id_foreign');
    }

    private function addSqliteForeignKey(string $table, string $column, string $referencedTable, string $constraint): void
    {
        if ($this->hasForeignKey($table, $column, $referencedTable) || $this->hasOrphanReference($table, $column, $referencedTable)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $referencedTable, $constraint): void {
            $blueprint->foreign($column, $constraint)
                ->references('id')
                ->on($referencedTable)
                ->restrictOnDelete();
        });
    }

    private function hasOrphanReference(string $table, string $column, string $referencedTable): bool
    {
        return DB::table($table)
            ->leftJoin($referencedTable, $table.'.'.$column, '=', $referencedTable.'.id')
            ->whereNotNull($table.'.'.$column)
            ->whereNull($referencedTable.'.id')
            ->exists();
    }

    private function hasForeignKey(string $table, string $column, string $referencedTable): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (
                $foreignKey['columns'] === [$column]
                && $foreignKey['foreign_table'] === $referencedTable
                && $foreignKey['foreign_columns'] === ['id']
            ) {
                return true;
            }
        }

        return false;
    }

    private function addPostgresForeignKey(string $table, string $column, string $referencedTable, string $constraint): void
    {
        if ($this->hasForeignKey($table, $column, $referencedTable)) {
            return;
        }

        DB::statement(
            "ALTER TABLE {$table} ADD CONSTRAINT {$constraint} FOREIGN KEY ({$column}) REFERENCES {$referencedTable} (id) ON DELETE RESTRICT NOT VALID"
        );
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
