<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantMembership extends Model
{
    public const ROLES = ['owner', 'admin', 'operator', 'reader'];
    protected $fillable = ['tenant_id', 'user_id', 'role', 'status'];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
