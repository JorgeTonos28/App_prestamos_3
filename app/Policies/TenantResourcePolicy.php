<?php

namespace App\Policies;

use App\Models\TenantMembership;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

class TenantResourcePolicy
{
    public function access(User $user, Model $resource, string $capability): bool
    {
        $id = app(TenantContext::class)->id();
        if (!$id || (int) $resource->tenant_id !== $id) return false;
        $membership = TenantMembership::where('tenant_id', $id)->where('user_id', $user->id)
            ->where('status', 'active')->first();
        return $membership && app(TenantMembershipPolicy::class)->access($user, $membership, $capability);
    }
}