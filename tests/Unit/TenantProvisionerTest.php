<?php

namespace Tests\Unit;

use App\Models\TenantDatabase;
use App\Services\Tenancy\TenantProvisioner;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TenantProvisionerTest extends TestCase
{
    #[DataProvider('invalidDatabaseNames')]
    public function test_invalid_database_names_are_rejected_before_provisioning(string $databaseName): void
    {
        $tenantDatabase = new TenantDatabase(['database_name' => $databaseName]);

        $this->expectException(InvalidArgumentException::class);

        app(TenantProvisioner::class)->provision($tenantDatabase);
    }

    public static function invalidDatabaseNames(): array
    {
        return [
            'too short' => ['ab'],
            'uppercase' => ['reloj_Tenant'],
            'sql injection attempt' => ['reloj_x"; DROP DATABASE postgres;--'],
            'too long' => ['a'.str_repeat('b', 63)],
        ];
    }
}
