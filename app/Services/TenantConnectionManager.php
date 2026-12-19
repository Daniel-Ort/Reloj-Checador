<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class TenantConnectionManager
{
    private ?array $originalConfig = null;

    private bool $active = false;

    public function activate(object $database): void
    {
        if ($this->active) {
            throw new RuntimeException('A tenant connection is already active for this request.');
        }

        $this->originalConfig = config('database.connections.tenant');
        $this->active = true;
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
    }

    public function release(): void
    {
        DB::purge('tenant');

        if ($this->originalConfig !== null) {
            config(['database.connections.tenant' => $this->originalConfig]);
        } else {
            $connections = config('database.connections');
            unset($connections['tenant']);
            config(['database.connections' => $connections]);
        }

        $this->originalConfig = null;
        $this->active = false;
    }
}
