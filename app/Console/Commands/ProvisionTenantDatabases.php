<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\TenantDatabase;
use App\Services\Tenancy\TenantProvisioner;
use Illuminate\Console\Command;
use Throwable;

class ProvisionTenantDatabases extends Command
{
    protected $signature = 'tenants:provision {tenant? : Tenant ID or slug} {--all : Provision all pending tenant databases}';

    protected $description = 'Create and migrate tenant databases.';

    public function handle(TenantProvisioner $provisioner): int
    {
        if ($this->option('all') && $this->argument('tenant')) {
            $this->error('Specify either a tenant or --all, not both.');

            return self::FAILURE;
        }

        if ($this->option('all')) {
            $databases = TenantDatabase::query()
                ->whereNull('schema_version')
                ->where('is_active', true)
                ->orderBy('id')
                ->get();

            if ($databases->isEmpty()) {
                $this->info('No pending tenant databases.');

                return self::SUCCESS;
            }
        } elseif ($tenant = $this->argument('tenant')) {
            $query = Tenant::query()->with('database');
            $tenantModel = ctype_digit((string) $tenant)
                ? $query->find($tenant)
                : $query->where('slug', $tenant)->first();

            if (! $tenantModel) {
                $this->error("Tenant [{$tenant}] was not found.");

                return self::FAILURE;
            }

            if (! $tenantModel->database) {
                $this->error("Tenant [{$tenant}] has no database registry record.");

                return self::FAILURE;
            }

            $databases = collect([$tenantModel->database]);
        } else {
            $this->error('Provide a tenant ID or slug, or use --all.');

            return self::FAILURE;
        }

        $failures = 0;

        foreach ($databases as $database) {
            try {
                $created = $provisioner->provision($database);
                $state = $created ? 'created' : 'already existed and was updated';
                $this->info("Tenant [{$database->tenant_id}] database [{$database->database_name}] {$state}.");
            } catch (Throwable $exception) {
                report($exception);
                $this->error("Tenant [{$database->tenant_id}] database [{$database->database_name}] failed: {$exception->getMessage()}");
                $failures++;
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
