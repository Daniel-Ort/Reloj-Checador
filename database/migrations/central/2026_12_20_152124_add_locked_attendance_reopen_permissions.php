<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tenant_users', 'can_reopen_locked_days')) {
            Schema::table('tenant_users', function (Blueprint $table): void {
                $table->boolean('can_reopen_locked_days')->default(false);
            });
        }

        if (! Schema::hasTable('tenant_reopen_permission_grants')) {
            Schema::create('tenant_reopen_permission_grants', function (Blueprint $table): void {
                $table->id();
                // Preserve historical identifiers when accounts or tenants are deleted.
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('target_user_id');
                $table->unsignedBigInteger('granted_by');
                $table->timestampTz('granted_at');
                $table->text('reason');
                $table->index(['tenant_id', 'target_user_id']);
            });
        }
    }

    public function down(): void
    {
        if ((Schema::hasTable('tenant_reopen_permission_grants') && DB::table('tenant_reopen_permission_grants')->exists())
            || (Schema::hasColumn('tenant_users', 'can_reopen_locked_days')
                && DB::table('tenant_users')->where('can_reopen_locked_days', true)->exists())) {
            throw new LogicException('Permission grants are audit records; use a forward migration.');
        }

        Schema::dropIfExists('tenant_reopen_permission_grants');

        if (Schema::hasColumn('tenant_users', 'can_reopen_locked_days')) {
            Schema::table('tenant_users', function (Blueprint $table): void {
                $table->dropColumn('can_reopen_locked_days');
            });
        }
    }
};
