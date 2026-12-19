<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class LocalDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('LocalDemoSeeder is restricted to local and testing environments.');
        }

        $now = now();
        $planCode = (string) env('LOCAL_TEST_PLAN_CODE', 'LOCAL_TEST');
        $tenantSlug = (string) env('LOCAL_TEST_TENANT_SLUG', 'demo');
        $email = (string) env('LOCAL_TEST_USER_EMAIL', 'test@example.com');
        $password = (string) env('LOCAL_TEST_USER_PASSWORD', 'password');

        DB::transaction(function () use ($now, $planCode, $tenantSlug, $email, $password): void {
            DB::table('plans')->updateOrInsert(
                ['code' => $planCode],
                [
                    'name' => 'Local test plan',
                    'limits' => '{}',
                    'billing_price_id' => null,
                    'is_active' => true,
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );

            $planId = DB::table('plans')->where('code', $planCode)->value('id');

            DB::table('users')->updateOrInsert(
                ['email' => $email],
                [
                    'name' => 'Test User',
                    'password' => Hash::make($password),
                    'email_verified_at' => $now,
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );

            $userId = DB::table('users')->where('email', $email)->value('id');

            DB::table('tenants')->updateOrInsert(
                ['slug' => $tenantSlug],
                [
                    'name' => 'Demo tenant',
                    'primary_domain' => env('LOCAL_TEST_TENANT_DOMAIN', '127.0.0.1'),
                    'plan_id' => $planId,
                    'status' => 'active',
                    'timezone' => env('LOCAL_TEST_TENANT_TIMEZONE', 'America/Mexico_City'),
                    'suspended_at' => null,
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );

            $tenantId = DB::table('tenants')->where('slug', $tenantSlug)->value('id');
            $tenantDatabase = (string) env('LOCAL_TEST_TENANT_DATABASE', 'relojchecador_tenant_test');
            $postgres = config('database.connections.pgsql');

            DB::table('tenant_databases')->updateOrInsert(
                ['tenant_id' => $tenantId],
                [
                    'database_name' => $tenantDatabase,
                    'host' => env('LOCAL_TEST_TENANT_DB_HOST', $postgres['host']),
                    'port' => env('LOCAL_TEST_TENANT_DB_PORT', $postgres['port']),
                    'username' => env('LOCAL_TEST_TENANT_DB_USERNAME', $postgres['username']),
                    'credential_secret_ref' => env('LOCAL_TEST_CREDENTIAL_SECRET_REF', 'local-env:DB_PASSWORD'),
                    'sslmode' => env('LOCAL_TEST_TENANT_DB_SSLMODE', $postgres['sslmode'] ?? 'prefer'),
                    'schema_version' => '2026_12_18_000000_create_labor_attendance_schema',
                    'last_migrated_at' => $now,
                    'is_active' => true,
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );

            DB::table('tenant_users')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $userId],
                [
                    'role' => 'tenant_admin',
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );
        });
    }
}