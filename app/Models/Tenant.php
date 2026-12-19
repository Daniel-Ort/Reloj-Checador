<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Tenant extends Model
{
    protected $fillable = ['name', 'slug', 'primary_domain', 'plan_id', 'status', 'timezone', 'suspended_at'];

    protected function casts(): array
    {
        return ['suspended_at' => 'datetime'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function database(): HasOne
    {
        return $this->hasOne(TenantDatabase::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    public function primaryAdministrator(): HasOne
    {
        return $this->hasOne(TenantUser::class)->where('role', 'tenant_admin')->oldestOfMany('id');
    }
}
