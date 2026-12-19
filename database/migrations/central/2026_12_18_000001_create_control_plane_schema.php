<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            throw new RuntimeException('Run the central users migration before the control-plane schema.');
        }

        if (! Schema::hasTable('plans')) {
            Schema::create('plans', function (Blueprint $table) {
                $table->id();
                $table->string('code', 64)->unique();
                $table->string('name');
                $table->jsonb('limits')->default('{}');
                $table->string('billing_price_id')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();
            });
        }

        if (! Schema::hasTable('tenants')) {
            Schema::create('tenants', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('slug', 100)->unique();
                $table->string('primary_domain')->nullable()->unique();
                $table->foreignId('plan_id')->nullable()->constrained('plans')->restrictOnDelete();
                $table->string('status', 20)->default('provisioning');
                $table->string('timezone', 64)->default('America/Mexico_City');
                $table->timestampTz('suspended_at')->nullable();
                $table->timestampsTz();
                $table->index(['status', 'plan_id'], 'tenants_status_plan_idx');
            });
        }

        if (! Schema::hasTable('tenant_databases')) {
            Schema::create('tenant_databases', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->unique()->constrained('tenants')->restrictOnDelete();
                $table->string('database_name', 63)->unique();
                $table->string('host');
                $table->smallInteger('port')->default(5432);
                $table->string('username');
                $table->string('credential_secret_ref');
                $table->string('sslmode', 16)->default('prefer');
                $table->string('schema_version', 64)->nullable();
                $table->timestampTz('last_migrated_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();
                $table->index(['is_active', 'host'], 'tenant_databases_active_host_idx');
            });
        }

        if (! Schema::hasTable('tenant_users')) {
            Schema::create('tenant_users', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('role', 32);
                $table->timestampsTz();
                $table->unique(['tenant_id', 'user_id'], 'tenant_users_membership_unique');
                $table->index(['user_id', 'role'], 'tenant_users_user_role_idx');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            $this->addPostgresConstraints();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_users');
        Schema::dropIfExists('tenant_databases');
        Schema::dropIfExists('tenants');
        Schema::dropIfExists('plans');
    }

    private function addPostgresConstraints(): void
    {
        DB::statement(<<<'SQL'
            DO $$ BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'plans_limits_object_check' AND conrelid = 'plans'::regclass) THEN
                    ALTER TABLE plans ADD CONSTRAINT plans_limits_object_check CHECK (jsonb_typeof(limits) = 'object');
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'tenants_status_check' AND conrelid = 'tenants'::regclass) THEN
                    ALTER TABLE tenants ADD CONSTRAINT tenants_status_check CHECK (status IN ('provisioning', 'active', 'suspended', 'cancelled'));
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'tenant_databases_port_check' AND conrelid = 'tenant_databases'::regclass) THEN
                    ALTER TABLE tenant_databases ADD CONSTRAINT tenant_databases_port_check CHECK (port BETWEEN 1 AND 65535);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'tenant_databases_sslmode_check' AND conrelid = 'tenant_databases'::regclass) THEN
                    ALTER TABLE tenant_databases ADD CONSTRAINT tenant_databases_sslmode_check CHECK (sslmode IN ('disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'));
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'tenant_users_role_check' AND conrelid = 'tenant_users'::regclass) THEN
                    ALTER TABLE tenant_users ADD CONSTRAINT tenant_users_role_check CHECK (role IN ('tenant_admin', 'manager', 'employee'));
                END IF;
            END $$;
            SQL);
    }
};