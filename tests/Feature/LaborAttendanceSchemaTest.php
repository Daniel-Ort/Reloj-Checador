<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LaborAttendanceSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_raw_punch_cannot_be_updated(): void
    {
        $punchId = $this->createPunch();

        $this->expectException(QueryException::class);

        DB::table('punches')->where('id', $punchId)->update([
            'punched_at' => '2026-12-18 10:00:00+00:00',
        ]);
    }

    public function test_raw_punch_cannot_be_deleted(): void
    {
        $punchId = $this->createPunch();

        $this->expectException(QueryException::class);

        DB::table('punches')->where('id', $punchId)->delete();
    }

    private function createPunch(): int
    {
        return (int) DB::table('punches')->insertGetId([
            'employee_id' => 1,
            'punched_at' => '2026-12-18 09:00:00+00:00',
            'direction' => 'in',
            'source' => 'web',
            'deduplication_key' => uniqid('punch-', true),
            'created_at' => now(),
        ]);
    }
}