<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('control_plane.super_admin.email');
        $password = config('control_plane.super_admin.password');

        if (! is_string($email) || $email === '' || ! is_string($password) || strlen($password) < 12) {
            throw new RuntimeException('Set SUPER_ADMIN_EMAIL and a SUPER_ADMIN_PASSWORD of at least 12 characters before seeding.');
        }

        DB::transaction(function () use ($email, $password): void {
            $now = now();
            $tenantId = DB::table('tenants')->where('slug', 'platform')->value('id');

            if (! $tenantId) {
                $tenantId = DB::table('tenants')->insertGetId([
                    'name' => 'Platform administration',
                    'slug' => 'platform',
                    'status' => 'active',
                    'timezone' => 'America/Mexico_City',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $user = User::updateOrCreate(
                ['email' => $email],
                [
                    'name' => config('control_plane.super_admin.name'),
                    'password' => Hash::make($password),
                    'is_active' => true,
                    'email_verified_at' => $now,
                ],
            );

            DB::table('tenant_users')->updateOrInsert(
                ['tenant_id' => $tenantId, 'user_id' => $user->id],
                ['role' => 'super_admin', 'created_at' => $now, 'updated_at' => $now],
            );
        });
    }
}
