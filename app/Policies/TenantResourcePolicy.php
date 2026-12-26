<?php
namespace App\Policies;

use App\Models\TenantMembership;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

class TenantResourcePolicy
{
    private function allows(User $user, Model $model, bool $write): bool
    {
        $id = app(TenantContext::class)->id();
        if (!$id || (int) $model->tenant_id !== $id) return false;
        $membership = TenantMembership::where('tenant_id', $id)->where('user_id', $user->id)->where('status', 'active')->first();
        return $membership && (!$write || in_array($membership->role, ['owner','admin','operator'], true));
    }

    public function view(User $user, Model $model): bool { return $this->allows($user, $model, false); }
    public function update(User $user, Model $model): bool { return $this->allows($user, $model, true); }
    public function delete(User $user, Model $model): bool { return $this->allows($user, $model, true); }
}
