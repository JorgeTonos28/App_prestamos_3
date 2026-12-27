<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantCommercialAccount extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'coverage_ended_at' => 'immutable_datetime',
            'grace_until' => 'immutable_datetime',
            'suspension_at' => 'immutable_datetime',
            'history_guard_started_at' => 'immutable_datetime',
            'last_domain_write_at' => 'immutable_datetime',
            'reconciliation_required_at' => 'immutable_datetime',
            'reconciliation_confirmed_at' => 'immutable_datetime',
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
