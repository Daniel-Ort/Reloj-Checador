<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TenantRequest;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantDatabase;
use App\Models\User;
use App\Services\PlanLimitService;
use App\Services\Tenancy\TenantPolicyConfigurationException;
use App\Services\Tenancy\TenantProvisioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class AdminTenantController extends Controller
{
    public function index(): View
    {
        return view('admin.tenants.index', [
            'tenants' => Tenant::with(['plan', 'database'])->withCount('memberships')->orderBy('name')->paginate(15),
        ]);
    }

    public function create(): View
    {
        return view('admin.tenants.form', [
            'tenant' => new Tenant,
            'plans' => Plan::where('is_active', true)->orderBy('name')->get(),
            'databaseDefaults' => $this->databaseDefaults(),
            'temporaryPassword' => null,
        ]);
    }

    public function store(TenantRequest $request, TenantProvisioner $provisioner, PlanLimitService $planLimits): RedirectResponse
    {
        $data = $request->validated();
        $database = $data['database'] ?? [];
        $adminName = $data['admin_name'];
        $adminEmail = $data['admin_email'];
        unset($data['database'], $data['admin_name'], $data['admin_email']);
        $data['suspended_at'] = $data['status'] === 'suspended' ? now() : null;
        $temporaryPassword = null;

        $tenant = DB::transaction(function () use ($data, $database, $adminName, $adminEmail, $planLimits, &$temporaryPassword): Tenant {
            $tenant = Tenant::create($data);
            $this->saveDatabase($tenant, $database);

            $user = User::query()->where('email', $adminEmail)->first();

            if (! $user) {
                $temporaryPassword = Str::password(16);
                $user = User::create([
                    'name' => $adminName,
                    'email' => $adminEmail,
                    'password' => $temporaryPassword,
                    'is_active' => true,
                ]);
            }

            if ($tenant->plan_id !== null) {
                $planLimits->assertCanAddUser((int) $tenant->id, (int) $user->id);
            } else {
                DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->firstOrFail();
            }

            $tenant->memberships()->updateOrCreate(
                ['user_id' => $user->id],
                ['role' => 'tenant_admin'],
            );

            return $tenant;
        });

        try {
            $provisioner->provision($tenant->database()->firstOrFail());
            $provisioningError = null;
        } catch (TenantPolicyConfigurationException $exception) {
            report($exception);
            $provisioningError = 'No se pudo completar el aprovisionamiento: '.$exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);
            $provisioningError = 'La empresa se creó, pero su base de datos quedó pendiente de aprovisionamiento. Revisa la conexión y vuelve a intentarlo desde esta página.';
        }

        $redirect = redirect()->route('admin.tenants.edit', $tenant);
        $redirect->with(
            $provisioningError === null ? 'status' : 'error',
            $provisioningError ?? 'Empresa creada y base de datos aprovisionada.',
        );

        if ($temporaryPassword !== null) {
            $redirect->with('tenant_admin_temporary_password', Crypt::encryptString($temporaryPassword));
        }

        return $redirect;
    }

    public function edit(Tenant $tenant, TenantProvisioner $provisioner): View
    {
        $tenant->load(['plan', 'database', 'primaryAdministrator.user', 'memberships.user']);
        $temporaryPassword = session()->pull('tenant_admin_temporary_password');
        $physicalDatabaseExists = null;
        $databaseStatusError = null;

        if ($tenant->database) {
            try {
                $physicalDatabaseExists = $provisioner->databaseExists($tenant->database);
            } catch (Throwable $exception) {
                report($exception);
                $databaseStatusError = 'No fue posible consultar PostgreSQL. Revisa la conexión administrativa.';
            }
        }

        return view('admin.tenants.form', [
            'tenant' => $tenant,
            'plans' => Plan::orderBy('name')->get(),
            'databaseDefaults' => $this->databaseDefaults(),
            'temporaryPassword' => $temporaryPassword === null ? null : Crypt::decryptString($temporaryPassword),
            'physicalDatabaseExists' => $physicalDatabaseExists,
            'databaseStatusError' => $databaseStatusError,
        ]);
    }

    public function provision(Tenant $tenant, TenantProvisioner $provisioner): RedirectResponse
    {
        $database = $tenant->database()->first();
        abort_if(! $database, 404);

        try {
            $created = $provisioner->provision($database);
            $message = $created
                ? 'Base de datos creada, migrada y aprovisionada.'
                : 'Base de datos existente actualizada correctamente.';

            return back()->with('status', $message);
        } catch (TenantPolicyConfigurationException $exception) {
            report($exception);

            return back()->with('error', 'No se pudo completar el aprovisionamiento: '.$exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'No se pudo aprovisionar la base de datos. Revisa PostgreSQL y los registros de la aplicación antes de reintentar.');
        }
    }

    public function update(TenantRequest $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validated();
        $database = $data['database'] ?? [];
        unset($data['database']);
        $data['suspended_at'] = $data['status'] === 'suspended' ? ($tenant->suspended_at ?? now()) : null;

        DB::transaction(function () use ($tenant, $data, $database): void {
            $tenant->update($data);
            $this->saveDatabase($tenant, $database);
        });

        return redirect()->route('admin.tenants.edit', $tenant)->with('status', 'Empresa actualizada.');
    }

    public function sendAdminPasswordReset(Tenant $tenant): RedirectResponse
    {
        $administrator = $tenant->primaryAdministrator()->with('user')->first();
        abort_if(! $administrator?->user, 404);

        $status = Password::sendResetLink(['email' => $administrator->user->email]);

        if ($status === Password::RESET_LINK_SENT) {
            return back()->with('status', 'Se envió un enlace para restablecer la contraseña.');
        }

        return back()->withErrors([
            'admin_password_reset' => __($status),
        ]);
    }

    private function saveDatabase(Tenant $tenant, array $database): void
    {
        $current = $tenant->database;
        $fields = ['database_name', 'host', 'port', 'username', 'credential_secret_ref', 'sslmode', 'schema_version', 'last_migrated_at', 'is_active'];
        $currentValues = $current?->only($fields) ?? [];
        $providedValues = array_filter($database, static fn ($value) => $value !== null && $value !== '');
        $defaults = Arr::only($this->databaseDefaults(), ['host', 'port', 'username', 'credential_secret_ref', 'sslmode']);
        $values = array_replace($defaults, $currentValues, $providedValues);
        $values['database_name'] = ($values['database_name'] ?? null) ?: $this->generatedDatabaseName($tenant);
        $values['schema_version'] ??= null;
        $values['is_active'] ??= true;

        if ($current !== null) {
            foreach (['database_name', 'host', 'port', 'username', 'credential_secret_ref', 'sslmode'] as $field) {
                if ((string) $current->getAttribute($field) !== (string) $values[$field]) {
                    $values['schema_version'] = null;
                    $values['operation_id'] = null;
                    $values['last_migrated_at'] = null;

                    break;
                }
            }
        }

        TenantDatabase::updateOrCreate(
            ['tenant_id' => $tenant->id],
            $values,
        );
    }

    private function databaseDefaults(): array
    {
        return config('tenancy.database', []);
    }

    private function generatedDatabaseName(Tenant $tenant): string
    {
        $prefix = strtolower((string) ($this->databaseDefaults()['prefix'] ?? 'reloj_'));
        $prefix = preg_replace('/[^a-z0-9_]/', '_', $prefix) ?? '';

        if (! preg_match('/^[a-z]/', $prefix)) {
            $prefix = 'reloj_'.$prefix;
        }

        if (! str_ends_with($prefix, '_')) {
            $prefix .= '_';
        }

        $slug = Str::slug($tenant->slug, '_') ?: 'empresa';
        $base = substr($prefix.$slug, 0, 63);
        $candidate = $base;
        $suffix = 2;

        while (TenantDatabase::query()
            ->where('database_name', $candidate)
            ->where('tenant_id', '!=', $tenant->id)
            ->exists()) {
            $ending = '_'.$suffix++;
            $candidate = substr($base, 0, 63 - strlen($ending)).$ending;
        }

        return $candidate;
    }
}
