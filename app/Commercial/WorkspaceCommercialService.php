<?php

namespace App\Commercial;

use App\Identity\CaonaIdentityClient;
use App\Identity\CoreProfile;
use App\Models\CommercialCheckoutAttempt;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkspaceCommercialService
{
    private const STATES = ['none', 'pending', 'active', 'canceling', 'renewal_pending', 'past_due', 'expired', 'blocked', 'manual'];
    private const OPEN = ['created', 'open', 'uncertain'];

    public function __construct(private CommercialCoreClient $core, private CommercialAudit $audit, private CaonaIdentityClient $identity) {}

    public function current(Tenant $tenant): ?TenantCommercialAccount
    {
        return TenantCommercialAccount::where('tenant_id', $tenant->id)->where('environment', 'sandbox')->first();
    }

    public function claim(Tenant $tenant, User $actor): TenantCommercialAccount
    {
        return DB::transaction(function () use ($tenant, $actor) {
            $this->lockOwner($tenant, $actor);
            $account = $this->current($tenant);
            if (!$account) {
                $account = TenantCommercialAccount::create(['tenant_id' => $tenant->id, 'owner_user_id' => $actor->id,
                    'environment' => 'sandbox', 'owner_revision' => 1, 'state' => 'unknown']);
                $this->audit->record('owner.claimed', $tenant->id, $actor->id, ['revision' => 1]);
            } elseif ((int) $account->owner_user_id !== (int) $actor->id) {
                if ($this->isOwner($tenant, (int) $account->owner_user_id)) throw new CommercialFailure('owner_required');
                $account->update(['owner_user_id' => $actor->id, 'owner_revision' => $account->owner_revision + 1,
                    'state' => 'unknown', 'valid_until' => null, 'last_error' => null]);
                $this->audit->record('owner.reclaimed', $tenant->id, $actor->id, ['revision' => $account->owner_revision]);
            }
            return $account;
        }, 3);
    }

    public function transfer(Tenant $tenant, User $actor, int $target): void
    {
        DB::transaction(function () use ($tenant, $actor, $target) {
            $account = $this->lockAccount($tenant, $actor);
            if ($target === (int) $actor->id || !$this->isOwner($tenant, $target)
                || !User::whereKey($target)->whereNotNull('caona_user_id')->exists()) throw new CommercialFailure('owner_required');
            $account->update(['owner_user_id' => $target, 'owner_revision' => $account->owner_revision + 1,
                'state' => 'unknown', 'valid_until' => null, 'last_error' => null]);
            $this->audit->record('owner.transferred', $tenant->id, $actor->id, ['revision' => $account->owner_revision]);
        }, 3);
    }

    public function fetch(Tenant $tenant, User $actor, string $token, string $action, ?string $offer = null, ?string $key = null): array
    {
        // Membership changes lock the same tenant row. Keep the authorization valid through dispatch.
        $result = DB::transaction(function () use ($tenant, $actor, $token, $action, $offer, $key) {
            $account = $this->lockAccount($tenant, $actor);
            try {
                if (!in_array($action, ['bind', 'status'], true) && $account->core_owner_revision !== $account->owner_revision) {
                    throw new CommercialFailure('core_conflict');
                }
                $data = $this->core->call($account, $tenant->public_id, $actor, $token, $action, $offer, $key);
                if (in_array($action, ['bind', 'status'], true)) $this->project($account, $tenant, $actor, $data);
                return $data;
            } catch (CommercialFailure $failure) {
                $account->update(['state' => 'unknown', 'covered_until' => null, 'valid_until' => null, 'last_error' => $failure->reason]);
                $this->audit->record('core.request_failed', $tenant->id, $actor->id, ['reason' => $failure->reason]);
                // Commit the invalidation before propagating the safe error.
                return ['_failure' => $failure->reason];
            }
        }, 3);
        return $this->unwrap($result);
    }

    private function unwrap(array $result): array
    {
        if (isset($result['_failure'])) throw new CommercialFailure($result['_failure']);
        return $result;
    }

    public function attempt(Tenant $tenant, User $actor, string $offer): CommercialCheckoutAttempt
    {
        if (!CoreProfile::validId($offer)) throw new CommercialFailure('offer_unavailable');
        return DB::transaction(function () use ($tenant, $actor, $offer) {
            $account = $this->lockAccount($tenant, $actor);
            if ($account->core_owner_revision !== $account->owner_revision) throw new CommercialFailure('core_conflict');
            $existing = CommercialCheckoutAttempt::where('commercial_account_id', $account->id)->whereIn('state', self::OPEN)
                ->where('owner_revision', $account->owner_revision)
                ->latest('id')->first();
            if ($existing) {
                if ($existing->offer_id !== $offer) throw new CommercialFailure('checkout_pending');
                return $existing;
            }
            $attempt = CommercialCheckoutAttempt::create(['commercial_account_id' => $account->id,
                'offer_id' => $offer, 'idempotency_key' => (string) Str::uuid(), 'state' => 'created',
                'owner_revision' => $account->owner_revision]);
            $this->audit->record('checkout.requested', $tenant->id, $actor->id, ['offer_id' => $offer]);
            return $attempt;
        }, 3);
    }

    public function latestAttempt(Tenant $tenant, User $actor): ?CommercialCheckoutAttempt
    {
        return DB::transaction(function () use ($tenant, $actor) {
            $account = $this->lockAccount($tenant, $actor);
            return CommercialCheckoutAttempt::where('commercial_account_id', $account->id)
                ->where('owner_revision', $account->owner_revision)->latest('id')->first();
        }, 3);
    }

    public function updateAttempt(Tenant $tenant, User $actor, CommercialCheckoutAttempt $attempt, string $state): void
    {
        if (!in_array($state, ['open', 'uncertain', 'completed', 'expired', 'failed'], true)) throw new CommercialFailure('invalid_core_response');
        DB::transaction(function () use ($tenant, $actor, $attempt, $state) {
            $account = $this->lockAccount($tenant, $actor);
            abort_unless((int) $attempt->commercial_account_id === (int) $account->id, 403);
            abort_unless($attempt->owner_revision === $account->owner_revision, 409);
            $attempt->update(['state' => $state]);
            $this->audit->record('checkout.observed', $tenant->id, $actor->id, ['state' => $state]);
        }, 3);
    }

    public function isOwner(Tenant $tenant, int $id): bool
    {
        return TenantMembership::where('tenant_id', $tenant->id)->where('user_id', $id)
            ->where('role', 'owner')->where('status', 'active')->exists();
    }

    private function lockOwner(Tenant $tenant, User $actor): void
    {
        $locked = Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== 'active' || !$actor->isFederated() || !$this->isOwner($locked, $actor->id)) {
            throw new CommercialFailure('owner_required');
        }
    }

    private function lockAccount(Tenant $tenant, User $actor): TenantCommercialAccount
    {
        $this->lockOwner($tenant, $actor);
        $account = $this->current($tenant);
        if (!$account || (int) $account->owner_user_id !== (int) $actor->id) throw new CommercialFailure('owner_required');
        return $account;
    }

    private function project(TenantCommercialAccount $account, Tenant $tenant, User $actor, array $data): void
    {
        if (($data['tenant'] ?? null) !== $tenant->public_id || ($data['owner'] ?? null) !== $actor->caona_user_id
            || ($data['revision'] ?? null) !== $account->owner_revision || ($data['environment'] ?? null) !== 'sandbox'
            || !CoreProfile::validId($data['account_id'] ?? null) || !CoreProfile::validId($data['organization_id'] ?? null)
            || !in_array($data['state'] ?? null, self::STATES, true)) throw new CommercialFailure('invalid_core_response');
        if (($account->core_account_id && $account->core_account_id !== $data['account_id'])
            || ($account->core_organization_id && $account->core_organization_id !== $data['organization_id'])) {
            throw new CommercialFailure('binding_conflict');
        }
        try {
            $verified = CarbonImmutable::parse($data['verified_at'] ?? '');
            $until = CarbonImmutable::parse($data['valid_until'] ?? '');
            $covered = isset($data['covered_until']) ? CarbonImmutable::parse($data['covered_until']) : null;
        } catch (\Throwable) { throw new CommercialFailure('invalid_core_response'); }
        if (!isset($data['verified_at'], $data['valid_until']) || $verified->isAfter(now()->addSeconds(5))
            || $verified->isBefore(now()->subMinutes(2)) || !$until->isAfter(now())
            || $until->isAfter($verified->addSeconds(35))) throw new CommercialFailure('invalid_core_response');
        if (in_array($data['state'], ['active', 'canceling', 'manual'], true)) {
            if (!$covered || !$covered->isAfter(now())) throw new CommercialFailure('invalid_core_response');
            if ($covered->isBefore($until)) $until = $covered;
        }
        if ($account->core_owner_revision !== $account->owner_revision) {
            // Core has confirmed the new owner and checked outstanding hosted operations.
            CommercialCheckoutAttempt::where('commercial_account_id', $account->id)
                ->where('owner_revision', '<', $account->owner_revision)->whereIn('state', self::OPEN)
                ->update(['state' => 'expired']);
        }
        $account->update(['core_account_id' => $data['account_id'], 'core_organization_id' => $data['organization_id'],
            'core_owner_revision' => $account->owner_revision,
            'state' => $data['state'], 'covered_until' => $covered, 'verified_at' => $verified,
            'valid_until' => $until, 'last_error' => null]);
    }
}
