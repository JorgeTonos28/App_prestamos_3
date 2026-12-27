<?php

namespace App\Commercial;

use App\Models\TenantCommercialAccount;

class CommercialPolicy
{
    public function archiveDays(): int
    {
        $days = filter_var(config('commercial.archive_days'), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 3650]]);
        if ($days === false) throw new CommercialWriteDenied('invalid_policy');
        return $days;
    }

    public function fresh(TenantCommercialAccount $account): bool
    {
        return $account->core_account_id && $account->core_organization_id
            && $account->owner_revision === $account->core_owner_revision
            && $account->verified_at && $account->valid_until && $account->valid_until->isFuture()
            && !$account->verified_at->isAfter(now()->addSeconds(5))
            && !$account->valid_until->isAfter($account->verified_at->addSeconds(30));
    }

    public function mode(TenantCommercialAccount $account): string
    {
        if ($account->state === 'blocked' || $account->policy_state === 'blocked') return 'blocked';
        if (!$this->fresh($account)) return $account->state === 'core_unavailable' ? 'core_unavailable' : 'sync_pending';
        if ($account->policy_state === 'active') {
            if (!$account->covered_until?->isFuture()) return 'sync_pending';
            return ($account->accrual_resume_requested_at || $account->accrual_suspended_at) ? 'reactivating' : 'active';
        }
        if ($account->policy_state === 'grace') {
            if ($account->accrual_suspended_at || !$account->grace_until?->isFuture() || !$account->coverage_ended_at
                || $account->coverage_ended_at->isFuture()) return 'sync_pending';
            return 'grace';
        }
        if ($account->policy_state === 'suspended' && $account->suspension_at && !$account->suspension_at->isFuture()) {
            return now()->greaterThanOrEqualTo($account->suspension_at->addDays($this->archiveDays()))
                ? 'archived' : 'suspended';
        }
        return match ($account->policy_state) {
            'none' => 'none',
            default => 'sync_pending',
        };
    }
}
