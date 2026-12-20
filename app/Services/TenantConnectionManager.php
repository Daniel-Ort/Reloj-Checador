<?php

namespace App\Services;

use App\Services\Tenancy\TenantProvisioner;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class TenantConnectionManager
{
    private ?array $originalConfig = null;

    private bool $active = false;

    public function activate(object $database): void
    {
        if ($this->active) {
            throw new RuntimeException('A tenant connection is already active for this request.');
        }

        $database = DB::connection()->table('tenant_databases')
            ->join('tenants', 'tenants.id', '=', 'tenant_databases.tenant_id')
            ->where('tenant_databases.id', $database->id ?? null)
            ->where('tenant_databases.tenant_id', $database->tenant_id ?? null)
            ->select('tenant_databases.*', 'tenants.status as tenant_status')
            ->first();

        abort_unless($database, 409, 'El destino de la empresa no está registrado.');
        abort_unless($database->tenant_status === 'active', 423, 'La empresa no está activa.');
        abort_unless($database->is_active && filled($database->operation_id), 409, 'El destino de la empresa no está verificado.');
        abort_unless($database->schema_version === TenantProvisioner::SCHEMA_VERSION, 426, 'La base de datos del tenant requiere una actualización de esquema.');

        $this->originalConfig = config('database.connections.tenant');
        $this->active = true;

        try {
            $config = config('database.connections.pgsql');
            $config['database'] = $database->database_name;
            $config['host'] = $database->host;
            $config['port'] = $database->port;
            $config['username'] = $database->username;
            $config['password'] = app(TenantCredentialResolver::class)->resolve($database->credential_secret_ref);
            $config['sslmode'] = $database->sslmode;
            $config['url'] = null;

            config(['database.connections.tenant' => $config]);
            DB::purge('tenant');
            DB::connection('tenant')->getPdo();
        } catch (Throwable $exception) {
            $this->release();
            throw $exception;
        }
    }

    public function release(): void
    {
        if (! $this->active) {
            return;
        }

        try {
            DB::purge('tenant');
        } finally {
            try {
                if ($this->originalConfig !== null) {
                    config(['database.connections.tenant' => $this->originalConfig]);
                } else {
                    $connections = config('database.connections');
                    unset($connections['tenant']);
                    config(['database.connections' => $connections]);
                }
            } finally {
                $this->originalConfig = null;
                $this->active = false;
            }
        }
    }
}
