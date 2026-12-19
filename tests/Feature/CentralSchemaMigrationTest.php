<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CentralSchemaMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_control_plane_schema_migration_is_repeatable(): void
    {
        $migration = require base_path('database/migrations/central/2026_12_18_000001_create_control_plane_schema.php');

        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasTable('plans'));
        $this->assertTrue(Schema::hasTable('tenants'));
        $this->assertTrue(Schema::hasTable('tenant_databases'));
        $this->assertTrue(Schema::hasTable('tenant_users'));
        $this->assertTrue(Schema::hasColumn('tenant_databases', 'credential_secret_ref'));
        $this->assertFalse(Schema::hasColumn('tenant_databases', 'password'));
    }
}