<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employees')) {
            Schema::create('employees', function (Blueprint $table) {
                $table->id();
                $table->string('employee_code', 64)->unique();
                $table->string('name');
                $table->string('pin_hash')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestampsTz();
            });
        } elseif (! Schema::hasColumn('employees', 'pin_hash')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->string('pin_hash')->nullable();
            });
        }

        if (! Schema::hasColumn('punches', 'client_event_id')) {
            Schema::table('punches', function (Blueprint $table) {
                $table->uuid('client_event_id')->nullable();
            });
        }

        if (! Schema::hasColumn('punches', 'recorded_by_user_id')) {
            Schema::table('punches', function (Blueprint $table) {
                $table->unsignedBigInteger('recorded_by_user_id')->nullable();
            });
        }

        if (! Schema::hasColumn('punches', 'source_channel')) {
            Schema::table('punches', function (Blueprint $table) {
                $table->string('source_channel', 64)->nullable();
            });
        }

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS punches_client_event_id_unique ON punches (client_event_id)');
    }

    public function down(): void
    {
        if (Schema::hasTable('employees') && DB::table('employees')->exists()) {
            throw new LogicException('Kiosk employee data exists; use a forward migration instead of rolling it back.');
        }

        if (Schema::hasTable('punches') && DB::table('punches')
            ->where(function ($query): void {
                $query->whereNotNull('client_event_id')
                    ->orWhereNotNull('recorded_by_user_id')
                    ->orWhereNotNull('source_channel');
            })
            ->exists()) {
            throw new LogicException('Kiosk punch audit data exists; use a forward migration instead of rolling it back.');
        }

        DB::statement('DROP INDEX IF EXISTS punches_client_event_id_unique');

        if (Schema::hasTable('punches')) {
            Schema::table('punches', function (Blueprint $table): void {
                $table->dropColumn(['client_event_id', 'recorded_by_user_id', 'source_channel']);
            });
        }

        Schema::dropIfExists('employees');
    }
};
