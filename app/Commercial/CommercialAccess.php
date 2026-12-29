<?php

namespace App\Commercial;

use App\Models\Loan;
use App\Models\LoanLedgerEntry;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Tenancy\TenantCapabilities;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CommercialAccess
{
    private int $depth = 0;
    private ?string $purpose = null;

    public function legacy(): bool
    {
        return app()->environment('local', 'testing') && config('commercial.legacy_development_writes') === true;
    }

    public function decision(int $tenantId, bool $refresh = true): string
    {
        if ($this->legacy()) return 'active';
        $tenant = Tenant::find($tenantId);
        if (!$tenant || $tenant->status !== 'active') return 'blocked';
        if (config('commercial.enabled') !== true || !CommercialEnvironment::available()) return 'sync_pending';
        $account = TenantCommercialAccount::where('tenant_id', $tenantId)->where('environment', CommercialEnvironment::value())->first();
        if (!$account) return 'none';
        if (!TenantMembership::where('tenant_id', $tenantId)->where('user_id', $account->owner_user_id)
            ->where('role', 'owner')->where('status', 'active')->exists()) return 'sync_pending';
        $policy = app(CommercialPolicy::class);
        if ($refresh && !$policy->fresh($account) && DB::transactionLevel() === 0) {
            app(WorkspaceCommercialService::class)->refreshOperationalProjection($tenant);
            $account->refresh();
        }
        return $policy->mode($account);
    }

    public function assertWritable(int $tenantId): void
    {
        $state = $this->decision($tenantId);
        if (!in_array($state, ['active', 'grace'], true)) throw new CommercialWriteDenied($state);
    }

    public function assertMessaging(int $tenantId): void
    {
        $this->assertWritable($tenantId);
        if (!$this->legacy() && TenantCommercialAccount::where('tenant_id', $tenantId)->where('environment', CommercialEnvironment::value())
            ->whereNotNull('reconciliation_required_at')->whereNull('reconciliation_confirmed_at')->exists()) {
            throw new CommercialWriteDenied('reconciliation_pending');
        }
    }

    public function assertQueuedMessaging(int $tenantId, ?int $queuedAt): void
    {
        $this->assertMessaging($tenantId);
        if ($this->legacy()) return;
        $required = TenantCommercialAccount::where('tenant_id', $tenantId)
            ->where('environment', CommercialEnvironment::value())->first()?->reconciliation_required_at;
        // Old jobs and jobs queued before the latest recovery must never be replayed.
        if ($queuedAt === null || ($required && $queuedAt <= $required->timestamp)) {
            throw new CommercialWriteDenied('stale_message');
        }
    }

    private function assertPurpose(int $tenantId, string $purpose): void
    {
        $state = $this->decision($tenantId);
        $allowed = match ($purpose) {
            'continuity' => ['active', 'grace', 'suspended'],
            'recovery' => ['reactivating'],
            default => [],
        };
        if (!in_array($state, $allowed, true)) throw new CommercialWriteDenied($state);
    }

    public function assertMutation(?Model $model = null): void
    {
        if ($this->legacy()) return;
        $id = app(TenantContext::class)->id();
        if (!$id || $this->depth < 1 || DB::transactionLevel() < 1) throw new CommercialWriteDenied('transaction_required');
        if ($this->purpose !== null) {
            if (!$model instanceof Loan && !$model instanceof LoanLedgerEntry) throw new CommercialWriteDenied('internal_resource');
            $this->assertPurpose($id, $this->purpose);
        } else {
            $this->assertWritable($id);
        }
    }

    public function run(int $tenantId, Closure $operation): mixed
    {
        return $this->transaction($tenantId, null, $operation);
    }

    // Only the named financial engines and recovery coordinator enter these capabilities.
    public function runInternal(int $tenantId, string $purpose, Closure $operation): mixed
    {
        if (!in_array($purpose, ['continuity', 'recovery'], true)) throw new CommercialWriteDenied('internal_resource');
        return $this->transaction($tenantId, $purpose, $operation);
    }

    private function transaction(int $tenantId, ?string $purpose, Closure $operation): mixed
    {
        if ($this->legacy()) return $operation();
        if (app(TenantContext::class)->id() !== $tenantId) throw new CommercialWriteDenied('tenant_required');
        $check = fn () => $purpose === null ? $this->assertWritable($tenantId) : $this->assertPurpose($tenantId, $purpose);
        $check();
        if ($this->depth > 0) {
            if ($this->purpose !== $purpose) throw new CommercialWriteDenied('capability_mismatch');
            return $operation();
        }
        return DB::transaction(function () use ($tenantId, $purpose, $operation, $check) {
            $tenant = Tenant::whereKey($tenantId)->lockForUpdate()->first();
            $account = TenantCommercialAccount::where('tenant_id', $tenantId)->where('environment', CommercialEnvironment::value())->lockForUpdate()->first();
            if (!$tenant || $tenant->status !== 'active' || !$account) throw new CommercialWriteDenied('blocked');
            if ($purpose === null && !app()->runningInConsole() && request()->user()) {
                $membership = TenantMembership::where('tenant_id', $tenantId)->where('user_id', request()->user()->id)
                    ->where('status', 'active')->first();
                $capability = request()->attributes->get('tenant_capability');
                if (!$membership || !$capability || !TenantCapabilities::allows($membership->role, $capability)) {
                    throw new CommercialWriteDenied('membership_revoked');
                }
            }
            $check();
            if ($purpose === 'continuity' && $this->decision($tenantId) === 'suspended' && $account->suspension_at) {
                app(HistoricalPortfolio::class)->freeze($account, $account->suspension_at);
            }
            $this->depth++;
            $this->purpose = $purpose;
            try {
                $result = $operation();
                // A transaction crossing a verified deadline rolls back.
                $check();
                $account->update(['last_domain_write_at' => now()->format('Y-m-d H:i:s.u')]);
                return $result;
            } finally {
                $this->depth--;
                $this->purpose = null;
            }
        }, 3);
    }

    public function loan(Loan $loan, Closure $operation): mixed
    {
        if ($this->legacy()) return $operation($loan);
        $tenantId = app(TenantContext::class)->id();
        if (!$tenantId || (int) $loan->tenant_id !== $tenantId) throw new CommercialWriteDenied('tenant_required');
        $locked = function () use ($loan, $operation) {
            return $operation(Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail());
        };
        $result = $this->depth > 0 ? $locked() : $this->run($tenantId, $locked);
        $loan->refresh();
        return $result;
    }
}
