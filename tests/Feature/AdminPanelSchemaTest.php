<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminPanelSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_have_an_active_flag_for_account_suspension(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'is_active'));
    }
}