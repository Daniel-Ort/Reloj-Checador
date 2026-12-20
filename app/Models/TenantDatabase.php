<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantDatabase extends Model
{
    protected $fillable = [
        'tenant_id', 'database_name', 'host', 'port', 'username', 'credential_secret_ref',
        'sslmode', 'schema_version', 'operation_id', 'last_migrated_at', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'last_migrated_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
