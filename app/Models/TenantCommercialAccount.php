<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantCommercialAccount extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'owner_revision' => 'integer',
            'core_owner_revision' => 'integer',
            'covered_until' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
            'accrual_suspended_at' => 'immutable_datetime',
            'accrual_resume_requested_at' => 'immutable_datetime',
            'accrual_resume_cursor' => 'integer',
            'accrual_resumed_at' => 'immutable_datetime',
        ];
    }
}
