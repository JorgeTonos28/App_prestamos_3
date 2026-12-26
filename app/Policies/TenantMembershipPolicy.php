<?php
namespace App\Policies;

use App\Models\TenantMembership;
use App\Models\User;

class TenantMembershipPolicy
{
    public function access(User $user, TenantMembership $membership, string $method, ?string $route): bool
    {
        if ($membership->user_id !== $user->id || $membership->status !== 'active') return false;
        if (str_starts_with($route ?? '', 'settings.') && !in_array($membership->role, ['owner','admin'], true)) return false;
        if (str_starts_with($route ?? '', 'tenants.members') && $membership->role !== 'owner') return false;
        return $method === 'GET' || $method === 'HEAD' || in_array($membership->role, ['owner','admin','operator'], true);
    }
}
