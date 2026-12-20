<?php

namespace App\Console\Commands;

use App\Models\TenantDatabase;
use App\Services\AttendanceRecalculationOutbox;
use App\Services\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RetryTenantAttendanceRecalculations extends Command
{
    protected $signature = 'attendance:retry-recalculations {tenant_id : Active tenant ID} {--limit=100 : Maximum requests to attempt}';

    protected $description = 'Retry pending attendance recalculations for one active tenant.';

    public function handle(TenantConnectionManager $connections, AttendanceRecalculationOutbox $outbox): int
    {
        $tenantId = (string) $this->argument('tenant_id');
        $limit = (string) $this->option('limit');
        if (! ctype_digit($tenantId) || (int) $tenantId < 1
            || ! ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 1000) {
            $this->error('Provide a positive tenant ID and a limit between 1 and 1000.');

            return self::FAILURE;
        }

        $database = TenantDatabase::query()
            ->where('tenant_id', (int) $tenantId)
            ->where('is_active', true)
            ->whereNotNull('schema_version')
            ->whereHas('tenant', fn ($query) => $query->where('status', 'active'))
            ->first();
        if ($database === null) {
            $this->error('The tenant or its database is not active and provisioned.');

            return self::FAILURE;
        }

        $activated = false;
        try {
            $connections->activate($database);
            $activated = true;
            $tenant = DB::connection('tenant');
            $requests = $tenant->table('attendance_recalculation_requests')
                ->whereIn('status', ['pending', 'failed'])
                ->orderByRaw('CASE WHEN last_attempt_at IS NULL THEN 0 ELSE 1 END')
                ->orderBy('last_attempt_at')->orderBy('id')
                ->limit((int) $limit)->get(['employee_id', 'punch_id']);
            foreach ($requests as $request) {
                $outbox->process($tenant, (int) $request->employee_id, (int) $request->punch_id);
            }

            $remaining = $tenant->table('attendance_recalculation_requests')
                ->whereIn('status', ['pending', 'failed'])->count();
            $this->info("Attempted {$requests->count()} requests; {$remaining} remain pending or failed.");

            return $remaining === 0 ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Tenant recalculation recovery could not be completed; requests remain durable.');

            return self::FAILURE;
        } finally {
            if ($activated) {
                $connections->release();
            }
        }
    }
}
