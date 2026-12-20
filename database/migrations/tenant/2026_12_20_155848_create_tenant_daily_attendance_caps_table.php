<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_daily_attendance_caps', function (Blueprint $table): void {
            $table->unsignedSmallInteger('year')->primary();
            $table->unsignedInteger('cap_minutes');
            $table->timestampsTz(6);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE tenant_daily_attendance_caps ADD CONSTRAINT tenant_daily_cap_valid CHECK (cap_minutes >= 0 AND (year <> 2027 OR cap_minutes <= 720))');
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $operation) {
                $name = 'tenant_daily_cap_nonnegative_'.strtolower($operation);
                DB::statement(<<<SQL
                    CREATE TRIGGER {$name}
                    BEFORE {$operation} ON tenant_daily_attendance_caps
                    WHEN NEW.cap_minutes < 0 OR (NEW.year = 2027 AND NEW.cap_minutes > 720)
                    BEGIN
                        SELECT RAISE(ABORT, 'invalid daily attendance cap');
                    END
                    SQL);
            }
        }

        DB::table('tenant_daily_attendance_caps')->insert([
            'year' => 2027,
            'cap_minutes' => 720,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        throw new LogicException('Attendance cap configuration is operational data; use a forward migration.');
    }
};
