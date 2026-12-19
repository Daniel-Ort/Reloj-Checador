<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use RuntimeException;

class TenantDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('TenantDatabaseSeeder is restricted to local and testing environments.');
        }

        $this->call(LaborLawPolicySeeder::class);
    }
}