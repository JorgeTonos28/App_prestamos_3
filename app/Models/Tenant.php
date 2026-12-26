<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

class Tenant extends Model
{
    protected $fillable = ['name', 'status'];
    protected $attributes = ['status' => 'active'];

    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant): void {
            $tenant->public_id ??= (string) Str::ulid();
        });
        static::updating(function (Tenant $tenant): void {
            if ($tenant->isDirty('public_id')) {
                throw new LogicException('Tenant public ID is immutable.');
            }
        });
    }

    public function memberships()
    {
        return $this->hasMany(TenantMembership::class);
    }
}
