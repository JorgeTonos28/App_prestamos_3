<?php

namespace App\Policies;

use App\Models\TenantMembership;
use App\Models\User;
use App\Tenancy\TenantCapabilities;

class TenantMembershipPolicy
{
    public function access(User $user, TenantMembership $membership, string $capability): bool
    {
        return (int) $membership->user_id === (int) $user->id
            && $membership->status === 'active'
            && $membership->tenant?->status === 'active'
            && TenantCapabilities::allows($membership->role, $capability);
    }
}