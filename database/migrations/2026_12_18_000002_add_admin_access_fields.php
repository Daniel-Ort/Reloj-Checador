<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function ($table) {
                $table->boolean('is_active')->default(true);
            });
        }

        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('tenant_users')) {
            DB::statement('ALTER TABLE tenant_users DROP CONSTRAINT IF EXISTS tenant_users_role_check');
            DB::statement(<<<'SQL'
                ALTER TABLE tenant_users
                ADD CONSTRAINT tenant_users_role_check
                CHECK (role IN ('super_admin', 'tenant_admin', 'manager', 'employee'))
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('tenant_users')) {
            DB::statement('ALTER TABLE tenant_users DROP CONSTRAINT IF EXISTS tenant_users_role_check');
            DB::statement(<<<'SQL'
                ALTER TABLE tenant_users
                ADD CONSTRAINT tenant_users_role_check
                CHECK (role IN ('tenant_admin', 'manager', 'employee'))
                SQL);
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function ($table) {
                $table->dropColumn('is_active');
            });
        }
    }
};
