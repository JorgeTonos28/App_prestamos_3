<?php

namespace App\Commercial;

use App\Models\Loan;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Tenancy\TenantCapabilities;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;

class CommercialAccess
{
    private int $depth = 0;
    public function legacy(): bool
    {
        return app()->environment('local', 'testing') && config('commercial.legacy_development_writes') === true;
    }

    public function decision(int $tenantId, bool $refresh = true): string
    {
        if ($this->legacy()) return 'active';
        $tenant = Tenant::find($tenantId);
        if (!$tenant || $tenant->status !== 'active') return 'blocked';
        if (config('commercial.enabled') !== true) return 'sync_pending';
        $account = TenantCommercialAccount::where('tenant_id', $tenantId)->where('environment', 'sandbox')->first();
        if (!$account) return 'unknown';
        if (!TenantMembership::where('tenant_id', $tenantId)->where('user_id', $account->owner_user_id)
            ->where('role', 'owner')->where('status', 'active')->exists()) return 'sync_pending';
        if ($refresh && !$this->fresh($account) && DB::transactionLevel() === 0) {
            app(WorkspaceCommercialService::class)->refreshOperationalProjection($tenant);
            $account->refresh();
        }
        if ($account->state === 'blocked') return 'blocked';
        if (!$this->fresh($account)) return $account->state === 'core_unavailable' ? 'core_unavailable' : 'sync_pending';
        return $account->state;
    }

    private function fresh(TenantCommercialAccount $account): bool
    {
        return $account->core_account_id && $account->core_organization_id
            && $account->owner_revision === $account->core_owner_revision
            && $account->verified_at && $account->valid_until && $account->valid_until->isFuture()
            && !$account->valid_until->isAfter($account->verified_at->addSeconds(30))
            && (!$account->covered_until || !$account->valid_until->isAfter($account->covered_until));
    }

    public function assertWritable(int $tenantId): void
    {
        $state = $this->decision($tenantId);
        if (!in_array($state, ['active', 'canceling', 'manual'], true)) throw new CommercialWriteDenied($state);
        $account = TenantCommercialAccount::where('tenant_id', $tenantId)->where('environment', 'sandbox')->first();
        if (!$this->legacy() && (!$account?->covered_until || !$account->covered_until->isFuture())) {
            throw new CommercialWriteDenied('expired');
        }
    }

    public function assertMutation(): void
    {
        if ($this->legacy()) return;
        $id = app(TenantContext::class)->id();
        if (!$id || $this->depth < 1 || DB::transactionLevel() < 1) throw new CommercialWriteDenied('transaction_required');
        $this->assertWritable($id);
    }

    // The account row serializes projection changes with financial commits.
    public function run(int $tenantId, Closure $operation): mixed
    {
        if ($this->legacy()) return $operation();
        $context = app(TenantContext::class)->id();
        if ($context !== $tenantId) throw new CommercialWriteDenied('tenant_required');
        $this->assertWritable($tenantId);
        return DB::transaction(function () use ($tenantId, $operation) {
            $tenant = Tenant::whereKey($tenantId)->lockForUpdate()->first();
            $account = TenantCommercialAccount::where('tenant_id', $tenantId)->where('environment', 'sandbox')->lockForUpdate()->first();
            if (!$tenant || $tenant->status !== 'active' || !$account) throw new CommercialWriteDenied('blocked');
            if (!app()->runningInConsole() && request()->user()) {
                $membership = TenantMembership::where('tenant_id', $tenantId)->where('user_id', request()->user()->id)
                    ->where('status', 'active')->first();
                $capability = request()->attributes->get('tenant_capability');
                if (!$membership || !$capability || !TenantCapabilities::allows($membership->role, $capability)) {
                    throw new CommercialWriteDenied('membership_revoked');
                }
            }
            $this->assertWritable($tenantId);
            $this->depth++;
            try {
                $result = $operation();
                // A transaction crossing the confirmed deadline rolls back in full.
                $this->assertWritable($tenantId);
                return $result;
            } finally {
                $this->depth--;
            }
        }, 3);
    }

    public function loan(Loan $loan, Closure $operation): mixed
    {
        if ($this->legacy()) return $operation($loan);
        $tenantId = app(TenantContext::class)->id();
        if (!$tenantId || (int) $loan->tenant_id !== $tenantId) throw new CommercialWriteDenied('tenant_required');
        $result = $this->run($tenantId, function () use ($loan, $operation) {
            $locked = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            return $operation($locked);
        });
        // Existing engines also rely on the caller's loan reflecting posted entries.
        $loan->refresh();
        return $result;
    }
}
