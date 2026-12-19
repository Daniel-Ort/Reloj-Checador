<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (Schema::hasTable('users') && ! Schema::hasTable('tenant_users')) {
            $migration = require base_path('database/migrations/central/2026_12_18_000001_create_control_plane_schema.php');
            $migration->up();
        }
    }

    protected function assignTestTenantRole(User $user, string $role = 'tenant_admin', string $status = 'active'): int
    {
        $now = now();
        $tenantId = (int) DB::table('tenants')->insertGetId([
            'name' => 'Test tenant '.$user->id,
            'slug' => 'test-tenant-'.$user->id,
            'status' => $status,
            'timezone' => 'America/Mexico_City',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('tenant_users')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'role' => $role,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $tenantId;
    }
}
