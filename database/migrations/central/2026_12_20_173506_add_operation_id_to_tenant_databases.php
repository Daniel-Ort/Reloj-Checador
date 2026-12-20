<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('tenant_databases', 'operation_id')) {
            Schema::table('tenant_databases', function (Blueprint $table) {
                $table->uuid('operation_id')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Keep operation IDs across application rollbacks; this nullable field is backward-compatible.
    }
};
