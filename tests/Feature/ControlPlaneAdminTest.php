<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Tenancy\TenantPolicyConfigurationException;
use App\Services\Tenancy\TenantProvisioner;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ControlPlaneAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $migration = require base_path('database/migrations/central/2026_12_18_000001_create_control_plane_schema.php');
        $migration->up();

        $provisioner = Mockery::mock(TenantProvisioner::class);
        $provisioner->shouldReceive('provision')->zeroOrMoreTimes()->andReturn(false);
        $provisioner->shouldReceive('databaseExists')->zeroOrMoreTimes()->andReturn(false);
        $this->app->instance(TenantProvisioner::class, $provisioner);
    }

    public function test_super_admin_can_create_tenant_user_and_membership(): void
    {
        $admin = $this->createUserWithRole('super_admin');
        $planId = $this->createPlan('TEST', 5);

        $this->actingAs($admin)->post(route('admin.tenants.store'), [
            'name' => 'Acme México',
            'slug' => 'acme-mx',
            'primary_domain' => 'acme.test',
            'plan_id' => $planId,
            'status' => 'active',
            'timezone' => 'America/Mexico_City',
            'admin_name' => 'Acme Admin',
            'admin_email' => 'admin@acme.test',
            'database' => [
                'database_name' => 'acme_test',
                'host' => '127.0.0.1',
                'port' => 5432,
                'username' => 'acme_app',
                'credential_secret_ref' => 'secret:acme-test',
                'sslmode' => 'require',
                'is_active' => '1',
            ],
        ])->assertRedirect();

        app(TenantProvisioner::class)->shouldHaveReceived('provision')->once();

        $tenantId = (int) DB::table('tenants')->where('slug', 'acme-mx')->value('id');
        $this->assertGreaterThan(0, $tenantId);

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Tenant Manager',
            'email' => 'manager@acme.test',
            'password' => 'A-Strong-Test-Passphrase-23',
            'password_confirmation' => 'A-Strong-Test-Passphrase-23',
            'is_active' => '1',
            'memberships' => [
                $tenantId => ['enabled' => '1', 'role' => 'tenant_admin'],
            ],
        ])->assertRedirect();

        $userId = DB::table('users')->where('email', 'manager@acme.test')->value('id');
        $this->assertDatabaseHas('tenant_users', [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'role' => 'tenant_admin',
        ]);

        $this->actingAs($admin)->get('/admin')->assertOk();
        $this->get(route('admin.tenants.index'))->assertOk()->assertSee('acme_test')->assertSee('secret:acme-test')->assertDontSee('acme_db_password');
        $this->get(route('admin.users.index'))->assertOk()->assertSee('manager@acme.test');
        $this->get(route('admin.tenants.edit', $tenantId))
            ->assertOk()
            ->assertSee('secret:acme-test')
            ->assertSee('Administrador principal')
            ->assertSee('admin@acme.test')
            ->assertDontSee('acme_db_password');
    }

    public function test_tenant_creation_autogenerates_database_and_initial_admin_without_technical_database_fields(): void
    {
        config([
            'tenancy.database.host' => 'tenant-db.test',
            'tenancy.database.port' => 5544,
            'tenancy.database.username' => 'tenant_runtime',
            'tenancy.database.credential_secret_ref' => 'secret:shared-tenant-db',
            'tenancy.database.sslmode' => 'verify-full',
            'tenancy.database.prefix' => 'reloj_',
        ]);
        $admin = $this->createUserWithRole('super_admin');

        $this->actingAs($admin)->post(route('admin.tenants.store'), [
            'name' => 'Nueva Empresa México',
            'plan_id' => '',
            'status' => 'provisioning',
            'timezone' => 'America/Mexico_City',
            'admin_name' => 'Administradora Inicial',
            'admin_email' => 'initial@nueva.test',
        ])->assertRedirect();

        $tenant = DB::table('tenants')->where('slug', 'nueva-empresa-mexico')->first();
        $this->assertNotNull($tenant);
        $this->assertDatabaseHas('tenant_databases', [
            'tenant_id' => $tenant->id,
            'database_name' => 'reloj_nueva_empresa_mexico',
            'host' => 'tenant-db.test',
            'port' => 5544,
            'username' => 'tenant_runtime',
            'credential_secret_ref' => 'secret:shared-tenant-db',
            'sslmode' => 'verify-full',
        ]);

        $user = DB::table('users')->where('email', 'initial@nueva.test')->first();
        $this->assertNotNull($user);
        $this->assertDatabaseHas('tenant_users', [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role' => 'tenant_admin',
        ]);

        $temporaryPasswordFlash = session('tenant_admin_temporary_password');
        $this->assertIsString($temporaryPasswordFlash);
        $this->assertNotSame($temporaryPasswordFlash, $user->password);
        $temporaryPassword = Crypt::decryptString($temporaryPasswordFlash);
        $this->assertIsString($temporaryPassword);
        $this->assertSame(16, strlen($temporaryPassword));
        $this->assertTrue(Hash::check($temporaryPassword, $user->password));
        $this->assertNotSame($temporaryPassword, $user->password);

        $this->get(route('admin.tenants.edit', $tenant->id))
            ->assertOk()
            ->assertSee($temporaryPassword)
            ->assertSee('Administrador principal')
            ->assertSee('initial@nueva.test');
        $this->get(route('admin.tenants.edit', $tenant->id))
            ->assertOk()
            ->assertDontSee($temporaryPassword);
    }

    public function test_generated_database_name_is_unique_and_existing_admin_password_is_not_changed(): void
    {
        $admin = $this->createUserWithRole('super_admin');
        $existingUser = User::factory()->create([
            'name' => 'Existing user',
            'email' => 'existing@repeat.test',
            'password' => Hash::make('Existing-Password-12345'),
        ]);

        foreach (['First', 'Second'] as $name) {
            $this->actingAs($admin)->post(route('admin.tenants.store'), [
                'name' => 'Repeat Company',
                'status' => 'active',
                'timezone' => 'America/Mexico_City',
                'admin_name' => $name,
                'admin_email' => 'existing@repeat.test',
            ])->assertRedirect();
        }

        $this->assertDatabaseHas('tenants', ['slug' => 'repeat-company']);
        $this->assertDatabaseHas('tenants', ['slug' => 'repeat-company-2']);
        $this->assertDatabaseHas('tenant_databases', ['database_name' => 'reloj_repeat_company']);
        $this->assertDatabaseHas('tenant_databases', ['database_name' => 'reloj_repeat_company_2']);
        $this->assertSame('Existing user', $existingUser->fresh()->name);
        $this->assertTrue(Hash::check('Existing-Password-12345', $existingUser->fresh()->password));
    }

    public function test_admin_can_view_database_state_and_request_provisioning_but_tenant_admin_cannot(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');
        $tenantId = $this->createTenant('provision-target', $this->createPlan('PROVISION', 5));
        $this->createTenantDatabase($tenantId, 'reloj_provision_target');

        $this->actingAs($superAdmin)
            ->get(route('admin.tenants.edit', $tenantId))
            ->assertOk()
            ->assertSee('Pendiente')
            ->assertSee('Aprovisionar / Actualizar BD');

        $this->actingAs($superAdmin)
            ->post(route('admin.tenants.provision', $tenantId))
            ->assertRedirect()
            ->assertSessionHas('status', 'Base de datos existente actualizada correctamente.');

        $tenantAdmin = $this->createUserWithRole('tenant_admin', 'provision-admin@test.local');
        DB::table('tenant_users')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $tenantAdmin->id,
            'role' => 'tenant_admin',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($tenantAdmin)
            ->get(route('admin.tenants.edit', $tenantId))
            ->assertForbidden();

        $this->actingAs($tenantAdmin)
            ->post(route('admin.tenants.provision', $tenantId))
            ->assertForbidden();
    }

    public function test_tenant_creation_keeps_registry_and_shows_safe_error_when_provisioning_fails(): void
    {
        $provisioner = Mockery::mock(TenantProvisioner::class);
        $provisioner->shouldReceive('provision')->once()->andThrow(new RuntimeException('sensitive database error'));
        $provisioner->shouldReceive('databaseExists')->zeroOrMoreTimes()->andReturn(false);
        $this->app->instance(TenantProvisioner::class, $provisioner);

        $admin = $this->createUserWithRole('super_admin');

        $this->actingAs($admin)->post(route('admin.tenants.store'), [
            'name' => 'Pending Company',
            'status' => 'provisioning',
            'timezone' => 'America/Mexico_City',
            'admin_name' => 'Pending Admin',
            'admin_email' => 'pending-admin@test.local',
        ])->assertRedirect()
            ->assertSessionHas('error', 'La empresa se creó, pero su base de datos quedó pendiente de aprovisionamiento. Revisa la conexión y vuelve a intentarlo desde esta página.');

        $this->assertDatabaseHas('tenants', ['slug' => 'pending-company']);
        $this->assertDatabaseHas('tenant_databases', ['database_name' => 'reloj_pending_company', 'schema_version' => null]);
    }

    public function test_tenant_creation_explains_incomplete_labor_policy_configuration(): void
    {
        $provisioner = Mockery::mock(TenantProvisioner::class);
        $provisioner->shouldReceive('provision')
            ->once()
            ->andThrow(new TenantPolicyConfigurationException(
                'Falta configurar LFT_MX_2027_POLICY_JSON con todos los límites laborales aprobados antes de sembrar.',
            ));
        $this->app->instance(TenantProvisioner::class, $provisioner);
        $admin = $this->createUserWithRole('super_admin');

        $this->actingAs($admin)->post(route('admin.tenants.store'), [
            'name' => 'Policy Pending Company',
            'status' => 'provisioning',
            'timezone' => 'America/Mexico_City',
            'admin_name' => 'Policy Admin',
            'admin_email' => 'policy-admin@test.local',
        ])->assertRedirect()
            ->assertSessionHas(
                'error',
                'No se pudo completar el aprovisionamiento: Falta configurar LFT_MX_2027_POLICY_JSON con todos los límites laborales aprobados antes de sembrar.',
            );

        $this->assertDatabaseHas('tenant_databases', [
            'database_name' => 'reloj_policy_pending_company',
            'schema_version' => null,
        ]);
    }

    public function test_tenant_provision_action_shows_missing_policy_configuration_error(): void
    {
        $admin = $this->createUserWithRole('super_admin');
        $tenantId = $this->createTenant('policy-provision', $this->createPlan('POLICY_PROVISION', 5));
        $this->createTenantDatabase($tenantId, 'reloj_policy_provision');

        $provisioner = Mockery::mock(TenantProvisioner::class);
        $provisioner->shouldReceive('provision')
            ->once()
            ->andThrow(new TenantPolicyConfigurationException(
                'Falta configurar LFT_MX_2027_POLICY_JSON con todos los límites laborales aprobados antes de sembrar.',
            ));
        $this->app->instance(TenantProvisioner::class, $provisioner);

        $this->actingAs($admin)
            ->post(route('admin.tenants.provision', $tenantId))
            ->assertRedirect()
            ->assertSessionHas(
                'error',
                'No se pudo completar el aprovisionamiento: Falta configurar LFT_MX_2027_POLICY_JSON con todos los límites laborales aprobados antes de sembrar.',
            );
    }

    public function test_invalid_database_identifier_is_rejected_by_tenant_form(): void
    {
        $admin = $this->createUserWithRole('super_admin');

        $this->actingAs($admin)->from(route('admin.tenants.create'))->post(route('admin.tenants.store'), [
            'name' => 'Unsafe Database',
            'status' => 'provisioning',
            'timezone' => 'America/Mexico_City',
            'admin_name' => 'Unsafe Admin',
            'admin_email' => 'unsafe-admin@test.local',
            'database' => ['database_name' => 'ab;DROP DATABASE x'],
        ])->assertRedirect(route('admin.tenants.create'))
            ->assertSessionHasErrors('database.database_name');

        $this->assertDatabaseMissing('tenants', ['slug' => 'unsafe-database']);
    }

    public function test_tenant_provision_command_accepts_tenant_id_and_slug(): void
    {
        $tenantId = $this->createTenant('command-target', $this->createPlan('COMMAND', 5));
        $this->createTenantDatabase($tenantId, 'reloj_command_target');

        $provisioner = Mockery::mock(TenantProvisioner::class);
        $provisioner->shouldReceive('provision')
            ->twice()
            ->with(Mockery::on(fn ($database): bool => (int) $database->tenant_id === $tenantId))
            ->andReturn(false);
        $this->app->instance(TenantProvisioner::class, $provisioner);

        $this->artisan('tenants:provision', ['tenant' => (string) $tenantId])
            ->expectsOutputToContain('already existed and was updated')
            ->assertExitCode(0);
        $this->artisan('tenants:provision', ['tenant' => 'command-target'])
            ->expectsOutputToContain('already existed and was updated')
            ->assertExitCode(0);
    }

    public function test_tenant_provision_all_only_processes_pending_databases(): void
    {
        $pendingTenant = $this->createTenant('command-pending', $this->createPlan('PENDING', 5));
        $completeTenant = $this->createTenant('command-complete', $this->createPlan('COMPLETE', 5));
        $inactiveTenant = $this->createTenant('command-inactive', $this->createPlan('INACTIVE', 5));
        $this->createTenantDatabase($pendingTenant, 'reloj_command_pending');
        $this->createTenantDatabase($completeTenant, 'reloj_command_complete');
        $this->createTenantDatabase($inactiveTenant, 'reloj_command_inactive');
        DB::table('tenant_databases')->where('tenant_id', $completeTenant)->update([
            'schema_version' => 'already-migrated',
        ]);
        DB::table('tenant_databases')->where('tenant_id', $inactiveTenant)->update([
            'is_active' => false,
        ]);

        $provisioner = Mockery::mock(TenantProvisioner::class);
        $provisioner->shouldReceive('provision')
            ->once()
            ->with(Mockery::on(fn ($database): bool => (int) $database->tenant_id === $pendingTenant))
            ->andReturn(false);
        $this->app->instance(TenantProvisioner::class, $provisioner);

        $this->artisan('tenants:provision', ['--all' => true])
            ->expectsOutputToContain('reloj_command_pending')
            ->assertExitCode(0);
    }

    public function test_super_admin_can_send_password_reset_link_to_tenant_primary_administrator(): void
    {
        Notification::fake();
        $admin = $this->createUserWithRole('super_admin');
        $tenantId = $this->createTenant('reset-tenant', $this->createPlan('RESET', 5));
        $tenantAdmin = User::factory()->create(['email' => 'reset@tenant.test']);
        $this->attachRole($tenantAdmin, 'tenant_admin', 'active', $tenantId);

        $this->actingAs($admin)
            ->post(route('admin.tenants.admin-password-reset', $tenantId))
            ->assertRedirect()
            ->assertSessionHas('status', 'Se envió un enlace para restablecer la contraseña.');

        Notification::assertSentTo($tenantAdmin, ResetPassword::class);
    }

    public function test_tenant_admin_and_employee_are_forbidden_from_admin_panel(): void
    {
        foreach (['tenant_admin', 'employee'] as $role) {
            $user = $this->createUserWithRole($role, $role.'@test.local');

            $this->actingAs($user)->get('/admin')->assertForbidden();
        }
    }

    public function test_login_redirects_super_admin_and_tenant_roles_to_authorized_panels(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin', 'superadmin@test.local', 'Admin-Password-12345');
        $tenantAdmin = $this->createUserWithRole('tenant_admin', 'tenantadmin@test.local', 'Tenant-Password-12345');
        $employee = $this->createUserWithRole('employee', 'employee@test.local', 'Employee-Password-12345');

        $this->post('/login', ['email' => $superAdmin->email, 'password' => 'Admin-Password-12345'])
            ->assertRedirect(route('admin.dashboard'));

        auth()->logout();
        $this->post('/login', ['email' => $tenantAdmin->email, 'password' => 'Tenant-Password-12345'])
            ->assertRedirect(route('tenant.dashboard'));

        auth()->logout();
        $this->post('/login', ['email' => $employee->email, 'password' => 'Employee-Password-12345'])
            ->assertRedirect(route('employee.clock'));
    }

    public function test_suspended_user_and_suspended_tenant_cannot_log_in(): void
    {
        $inactiveUser = User::factory()->create([
            'email' => 'inactive@test.local',
            'password' => Hash::make('Inactive-Password-12345'),
            'is_active' => false,
        ]);
        $this->attachRole($inactiveUser, 'tenant_admin');

        $this->from('/login')->post('/login', [
            'email' => 'inactive@test.local',
            'password' => 'Inactive-Password-12345',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');

        $suspendedUser = User::factory()->create([
            'email' => 'suspended@test.local',
            'password' => Hash::make('Suspended-Password-12345'),
        ]);
        $this->attachRole($suspendedUser, 'tenant_admin', 'suspended');

        $this->from('/login')->post('/login', [
            'email' => 'suspended@test.local',
            'password' => 'Suspended-Password-12345',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');
    }

    public function test_plan_user_limit_is_enforced_transactionally(): void
    {
        $admin = $this->createUserWithRole('super_admin');
        $planId = $this->createPlan('ONE_SEAT', 1);
        $tenantId = $this->createTenant('one-seat', $planId);
        $existing = User::factory()->create();
        $this->attachRole($existing, 'tenant_admin', 'active', $tenantId);

        $this->actingAs($admin)->from('/admin/users/create')->post(route('admin.users.store'), [
            'name' => 'Second User',
            'email' => 'second@one-seat.test',
            'password' => 'Second-User-Password-123',
            'password_confirmation' => 'Second-User-Password-123',
            'is_active' => '1',
            'memberships' => [$tenantId => ['enabled' => '1', 'role' => 'employee']],
        ])->assertSessionHasErrors('memberships');

        $this->assertDatabaseMissing('users', ['email' => 'second@one-seat.test']);
    }

    public function test_tenant_user_cannot_access_suspended_tenant_workspace(): void
    {
        $user = $this->createUserWithRole('tenant_admin', 'suspended-workspace@test.local', 'Workspace-Password-12345', 'suspended');

        $this->actingAs($user)->withSession(['active_tenant_id' => $user->memberships()->value('tenant_id')])
            ->get(route('tenant.dashboard'))
            ->assertForbidden();
    }

    public function test_tenant_workspace_reports_pending_provisioning_without_exposing_a_database_exception(): void
    {
        $user = $this->createUserWithRole('tenant_admin', 'pending-workspace@test.local');
        $tenantId = (int) $user->memberships()->value('tenant_id');
        $this->createTenantDatabase($tenantId, 'reloj_pending_workspace');

        $this->actingAs($user)->withSession(['active_tenant_id' => $tenantId])
            ->get(route('tenant.dashboard'))
            ->assertStatus(503)
            ->assertDontSee('SQLSTATE');
    }

    private function createUserWithRole(string $role, string $email = 'admin@test.local', string $password = 'Admin-Password-12345', string $tenantStatus = 'active'): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'password' => Hash::make($password),
            'is_active' => true,
        ]);

        $this->attachRole($user, $role, $tenantStatus);

        return $user;
    }

    private function attachRole(User $user, string $role, string $tenantStatus = 'active', ?int $tenantId = null): void
    {
        $tenantId ??= $this->createTenant('tenant-'.$user->id, $this->createPlan('plan-'.$user->id, 10), $tenantStatus);

        DB::table('tenant_users')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'role' => $role,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createPlan(string $code, int $maxUsers): int
    {
        return (int) DB::table('plans')->insertGetId([
            'code' => $code,
            'name' => $code,
            'limits' => json_encode(['max_users' => $maxUsers]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTenant(string $slug, int $planId, string $status = 'active'): int
    {
        return (int) DB::table('tenants')->insertGetId([
            'name' => $slug,
            'slug' => $slug,
            'plan_id' => $planId,
            'status' => $status,
            'timezone' => 'America/Mexico_City',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTenantDatabase(int $tenantId, string $databaseName): void
    {
        DB::table('tenant_databases')->insert([
            'tenant_id' => $tenantId,
            'database_name' => $databaseName,
            'host' => '127.0.0.1',
            'port' => 5432,
            'username' => 'tenant_user',
            'credential_secret_ref' => 'local-env:DB_PASSWORD',
            'sslmode' => 'prefer',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
