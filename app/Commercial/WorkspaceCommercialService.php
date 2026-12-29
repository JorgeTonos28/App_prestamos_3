<?php

namespace App\Commercial;

use App\Identity\CaonaIdentityClient;
use App\Identity\CoreProfile;
use App\Models\CommercialCheckoutAttempt;
use App\Models\CommercialOwnerTransfer;
use App\Models\PlatformOperator;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkspaceCommercialService
{
    private const STATES = ['none', 'pending', 'checkout_uncertain', 'sync_pending', 'active', 'canceling', 'renewal_pending', 'past_due', 'expired', 'blocked', 'manual', 'exception', 'activation_required'];
    private const OPEN = ['created', 'open', 'uncertain'];

    public function __construct(private CommercialCoreClient $core, private CommercialAudit $audit, private CaonaIdentityClient $identity) {}

    public function current(Tenant $tenant): ?TenantCommercialAccount
    {
        return TenantCommercialAccount::where('tenant_id', $tenant->id)->where('environment', CommercialEnvironment::value())->first();
    }

    // Read-only service credential. No owner token is stored or reused by workers.
    public function refreshOperationalProjection(Tenant $tenant): void
    {
        $account = $this->current($tenant);
        if (!$account || !$account->core_account_id || $this->pending($account)) return;
        $owner = User::find($account->owner_user_id);
        if (!$owner || !$owner->isFederated() || !$this->isOwner($tenant, $owner->id)) return;
        try {
            $data = app(CommercialStatusClient::class)->status($tenant->public_id, $account->environment);
            DB::transaction(function () use ($tenant, $account, $owner, $data) {
                $locked = $this->lockOwnerRow($tenant);
                $current = $this->current($locked);
                if (!$current || $current->owner_revision !== $account->owner_revision
                    || $current->owner_user_id !== $owner->id || $this->pending($current)
                    || !$this->isOwner($locked, $owner->id) || $locked->status !== 'active') return;
                if ($current->verified_at && is_string($data['verified_at'] ?? null)
                    && CarbonImmutable::parse($data['verified_at'])->isBefore($current->verified_at)) return;
                $this->project($current, $locked, $owner, $data);
            }, 3);
        } catch (CommercialFailure|\Carbon\Exceptions\InvalidFormatException $failure) {
            DB::transaction(function () use ($tenant, $account, $failure) {
                $this->lockOwnerRow($tenant);
                $current = $this->current($tenant);
                if (!$current || $current->owner_revision !== $account->owner_revision || $this->pending($current)) return;
                // A transport failure cannot erase a previously observed security block.
                $state = $current->state === 'blocked' ? 'blocked'
                    : ($failure instanceof CommercialFailure && $failure->reason === 'core_unavailable' ? 'core_unavailable' : 'sync_pending');
                $current->update(['state' => $state, 'valid_until' => null, 'last_error' => $failure instanceof CommercialFailure ? $failure->reason : 'invalid_core_response']);
            }, 3);
        }
    }

    public function claim(Tenant $tenant, User $actor): TenantCommercialAccount
    {
        $this->assertActions('bind');
        return DB::transaction(function () use ($tenant, $actor) {
            $this->lockOwner($tenant, $actor);
            $account = $this->current($tenant);
            if (!$account) {
                $account = TenantCommercialAccount::create(['tenant_id' => $tenant->id, 'owner_user_id' => $actor->id,
                    'environment' => CommercialEnvironment::value(), 'owner_revision' => 1, 'state' => 'unknown']);
                $this->audit->record('owner.claimed', $tenant->id, $actor->id, ['revision' => 1]);
            } elseif ((int) $account->owner_user_id !== (int) $actor->id) throw new CommercialFailure('owner_required');
            $this->assertNoTransfer($account);
            return $account;
        }, 3);
    }

    public function pending(TenantCommercialAccount $account): ?CommercialOwnerTransfer
    {
        return CommercialOwnerTransfer::where('commercial_account_id', $account->id)->where('state', 'pending')->first();
    }

    public function transfer(Tenant $tenant, User $actor, int $target): CommercialOwnerTransfer
    {
        $this->assertSandboxActions();
        return DB::transaction(function () use ($tenant, $actor, $target) {
            $account = $this->lockAccount($tenant, $actor);
            if ($pending = $this->pending($account)) {
                if ((int) $pending->from_user_id === (int) $actor->id && (int) $pending->to_user_id === $target) return $pending;
                throw new CommercialFailure('transfer_pending');
            }
            if ($target === (int) $actor->id || !$this->isOwner($tenant, $target)
                || !User::whereKey($target)->whereNotNull('caona_user_id')->exists()
                || $account->core_owner_revision !== $account->owner_revision || !$account->core_account_id) {
                throw new CommercialFailure('owner_required');
            }
            return $this->prepare($tenant, $account, $target, $actor, 'owner.transfer_requested');
        }, 3);
    }

    public function requestRecovery(Tenant $tenant, User $operator, int $target, string $reference): CommercialOwnerTransfer
    {
        $this->assertSandboxActions();
        return DB::transaction(function () use ($tenant, $operator, $target, $reference) {
            $this->lockOwnerRow($tenant);
            if (!$operator->isFederated() || !PlatformOperator::where('user_id', $operator->id)->where('active', true)->exists()
                || !preg_match('/^[A-Za-z0-9._-]{3,120}$/D', $reference)) throw new CommercialFailure('owner_required');
            $account = $this->current($tenant);
            if (!$account || $this->pending($account) || $this->isOwner($tenant, (int) $account->owner_user_id)
                || !$this->isOwner($tenant, $target) || !User::whereKey($target)->whereNotNull('caona_user_id')->exists()
                || $account->core_owner_revision !== $account->owner_revision || !$account->core_account_id) {
                throw new CommercialFailure('core_conflict');
            }
            $transfer = $this->prepare($tenant, $account, $target, $operator, 'owner.recovery_requested');
            $this->audit->record('owner.recovery_authorized', $tenant->id, $operator->id,
                ['reference' => $reference, 'target_user_id' => $target]);
            return $transfer;
        }, 3);
    }

    private function prepare(Tenant $tenant, TenantCommercialAccount $account, int $target, User $actor, string $event): CommercialOwnerTransfer
    {
        $transfer = CommercialOwnerTransfer::create(['id' => (string) Str::uuid(), 'commercial_account_id' => $account->id,
            'from_user_id' => $account->owner_user_id, 'to_user_id' => $target, 'base_revision' => $account->owner_revision,
            'state' => 'pending']);
        $account->update(['state' => 'sync_pending', 'covered_until' => null, 'valid_until' => null, 'last_error' => null]);
        $this->audit->record($event, $tenant->id, $actor->id, ['revision' => $account->owner_revision, 'target_user_id' => $target]);
        return $transfer;
    }

    public function reconcile(Tenant $tenant, User $actor, #[\SensitiveParameter] string $token, ?string $adminReference = null): CommercialOwnerTransfer
    {
        $this->assertSandboxActions();
        return DB::transaction(function () use ($tenant, $actor, $token, $adminReference) {
            if ($adminReference === null) $this->lockOwner($tenant, $actor);
            else {
                $this->lockOwnerRow($tenant);
                if (!$actor->isFederated() || !PlatformOperator::where('user_id', $actor->id)->where('active', true)->exists()
                    || !preg_match('/^[A-Za-z0-9._-]{3,120}$/D', $adminReference)) throw new CommercialFailure('owner_required');
            }
            $account = $this->current($tenant);
            $transfer = $account ? $this->pending($account) : null;
            if (!$transfer || ($adminReference === null && !in_array((int) $actor->id, [(int) $transfer->from_user_id, (int) $transfer->to_user_id], true))) {
                throw new CommercialFailure('owner_required');
            }
            $from = User::findOrFail($transfer->from_user_id);
            $to = User::findOrFail($transfer->to_user_id);
            if ($adminReference !== null && ($this->isOwner($tenant, $from->id) || $this->isOwner($tenant, $to->id))) {
                throw new CommercialFailure('owner_required');
            }
            $cancel = !$this->isOwner($tenant, $to->id);
            if ($cancel && $adminReference === null && (int) $actor->id !== (int) $from->id) throw new CommercialFailure('transfer_pending');
            $intent = ['transfer_id' => $transfer->id, 'from' => $from->caona_user_id, 'to' => $to->caona_user_id];
            if ($adminReference !== null) {
                $intent['reference'] = $adminReference;
                $this->audit->record('owner.transfer_admin_requested', $tenant->id, $actor->id, ['reference' => $adminReference]);
            }
            try {
                $data = $this->core->call($account, $tenant->public_id, $actor, $token,
                    $adminReference !== null ? 'transfer-admin-cancel' : ($cancel ? 'transfer-cancel' : 'transfer'), transfer: $intent);
                $state = $data['state'] ?? null;
                $expectedOwner = $state === 'committed' ? $to->caona_user_id : $from->caona_user_id;
                $revision = $state === 'committed' ? $transfer->base_revision + 1 : $transfer->base_revision;
                if (!in_array($state, ['pending', 'committed', 'canceled'], true) || ($data['transfer_id'] ?? null) !== $transfer->id
                    || ($data['tenant'] ?? null) !== $tenant->public_id || ($data['environment'] ?? null) !== 'sandbox'
                    || ($data['account_id'] ?? null) !== $account->core_account_id
                    || ($data['organization_id'] ?? null) !== $account->core_organization_id
                    || ($data['owner'] ?? null) !== $expectedOwner || ($data['revision'] ?? null) !== $revision) {
                    throw new CommercialFailure('invalid_core_response');
                }
                if ($state === 'committed') {
                    // Record the confirmed Core owner even if membership was revoked. The membership check still denies operation.
                    $account->update(['owner_user_id' => $to->id, 'owner_revision' => $revision, 'core_owner_revision' => $revision,
                        'state' => 'unknown', 'covered_until' => null, 'valid_until' => null, 'last_error' => null]);
                    $transfer->update(['state' => 'completed', 'blocker' => null]);
                    CommercialCheckoutAttempt::where('commercial_account_id', $account->id)
                        ->where('owner_revision', '<', $revision)->whereIn('state', self::OPEN)
                        ->update(['state' => 'superseded']);
                    $this->audit->record('owner.transfer_confirmed', $tenant->id, $actor->id, ['revision' => $revision]);
                } elseif ($state === 'canceled') {
                    $transfer->update(['state' => 'canceled', 'blocker' => null]);
                    $account->update(['state' => 'unknown', 'valid_until' => null, 'last_error' => null]);
                    $this->audit->record('owner.transfer_canceled', $tenant->id, $actor->id);
                } else {
                    $blocker = in_array($data['blocker'] ?? null, ['portal_unconfirmed', 'checkout_unconfirmed', 'account_blocked', 'target_unavailable'], true)
                        ? $data['blocker'] : 'core_conflict';
                    $transfer->update(['blocker' => $blocker]);
                }
                if ($adminReference !== null) {
                    $this->audit->record('owner.transfer_admin_reconciled', $tenant->id, $actor->id,
                        ['reference' => $adminReference, 'state' => $state]);
                }
            } catch (CommercialFailure $failure) {
                $transfer->update(['blocker' => $failure->reason]);
                $this->audit->record('owner.transfer_retry', $tenant->id, $actor->id, ['reason' => $failure->reason]);
            }
            return $transfer->fresh();
        }, 3);
    }

    public function fetch(Tenant $tenant, User $actor, string $token, string $action, ?string $offer = null, ?string $key = null): array
    {
        $this->assertActions($action);
        // Membership changes lock the same tenant row. Keep the authorization valid through dispatch.
        $result = DB::transaction(function () use ($tenant, $actor, $token, $action, $offer, $key) {
            $account = $this->lockAccount($tenant, $actor);
            $this->assertNoTransfer($account);
            try {
                if (!in_array($action, ['bind', 'status'], true) && $account->core_owner_revision !== $account->owner_revision) {
                    throw new CommercialFailure('core_conflict');
                }
                $data = $this->core->call($account, $tenant->public_id, $actor, $token, $action, $offer, $key);
                if (in_array($action, ['bind', 'status'], true)) $this->project($account, $tenant, $actor, $data);
                return $data;
            } catch (CommercialFailure $failure) {
                $account->update(['state' => $account->state === 'blocked' ? 'blocked'
                        : ($failure->reason === 'core_unavailable' ? 'core_unavailable' : 'sync_pending'),
                    'valid_until' => null, 'last_error' => $failure->reason]);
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
            $this->assertNoTransfer($account);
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
            $this->lockOwnerRow($tenant);
            $account = $this->current($tenant);
            if (!$account || !$this->isOwner($tenant, $actor->id) || (int) $account->owner_user_id !== (int) $actor->id
                || (int) $attempt->commercial_account_id !== (int) $account->id
                || $attempt->owner_revision !== $account->owner_revision || $this->pending($account)) return;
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
        $locked = $this->lockOwnerRow($tenant);
        if ($locked->status !== 'active' || !$actor->isFederated() || !$this->isOwner($locked, $actor->id)) {
            throw new CommercialFailure('owner_required');
        }
    }

    private function lockOwnerRow(Tenant $tenant): Tenant
    {
        return Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
    }

    private function assertNoTransfer(TenantCommercialAccount $account): void
    {
        if ($this->pending($account)) throw new CommercialFailure('transfer_pending');
    }

    private function lockAccount(Tenant $tenant, User $actor): TenantCommercialAccount
    {
        $this->lockOwner($tenant, $actor);
        $account = $this->current($tenant);
        if (!$account || (int) $account->owner_user_id !== (int) $actor->id) throw new CommercialFailure('owner_required');
        return $account;
    }

    private function assertSandboxActions(): void
    {
        if (CommercialEnvironment::value() !== 'sandbox') throw new CommercialFailure('commercial_disabled');
    }

    private function assertActions(string $action): void
    {
        if (!CommercialEnvironment::actionsAvailable()
            || (CommercialEnvironment::value() === 'live'
                && !in_array($action, ['bind', 'catalog', 'status', 'checkout', 'checkout-status', 'portal'], true))) {
            throw new CommercialFailure('commercial_disabled');
        }
    }

    private function project(TenantCommercialAccount $account, Tenant $tenant, User $actor, array $data): void
    {
        if (($data['tenant'] ?? null) !== $tenant->public_id || ($data['owner'] ?? null) !== $actor->caona_user_id
            || ($data['revision'] ?? null) !== $account->owner_revision || ($data['environment'] ?? null) !== $account->environment
            || !CoreProfile::validId($data['account_id'] ?? null) || !CoreProfile::validId($data['organization_id'] ?? null)
            || !in_array($data['state'] ?? null, self::STATES, true)
            || ($account->environment !== 'live' && in_array($data['state'], ['exception', 'activation_required'], true))
            || ($account->environment === 'live' && $data['state'] === 'manual')) throw new CommercialFailure('invalid_core_response');
        if (($account->core_account_id && $account->core_account_id !== $data['account_id'])
            || ($account->core_organization_id && $account->core_organization_id !== $data['organization_id'])) {
            throw new CommercialFailure('binding_conflict');
        }
        $policy = $data['operational_policy'] ?? null;
        if (!is_array($policy) || ($policy['revision'] ?? null) !== 1
            || !in_array($policy['state'] ?? null, ['active','grace','suspended','blocked','none','pending','unknown'], true)) {
            throw new CommercialFailure('invalid_core_response');
        }
        $date = static function ($value): ?CarbonImmutable {
            if ($value === null) return null;
            if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
                throw new CommercialFailure('invalid_core_response');
            }
            try { return CarbonImmutable::parse($value)->setTimezone(config('app.timezone')); }
            catch (\Throwable) { throw new CommercialFailure('invalid_core_response'); }
        };
        $verified = $date($data['verified_at'] ?? null);
        $until = $date($data['valid_until'] ?? null);
        $covered = $date($data['covered_until'] ?? null);
        $started = $date($data['coverage_started_at'] ?? null);
        $ended = $date($policy['coverage_ended_at'] ?? null);
        $grace = $date($policy['grace_until'] ?? null);
        $cutoff = $date($policy['suspension_at'] ?? null);
        $mode = $policy['state'];
        if (!$verified || !$until || $verified->isAfter(now()->addSeconds(5)) || $verified->isBefore(now()->subMinutes(2))
            || !$until->isAfter(now()) || $until->isAfter($verified->addSeconds(35))
            || ($mode === 'active' && (!$covered || !$covered->isFuture() || !$started || $started->isAfter($verified)))
            || ($mode === 'grace' && (!$ended || !$grace || !$cutoff || $ended->isFuture() || !$grace->isFuture()
                || !$grace->equalTo($cutoff) || $grace->isAfter($ended->addHours(168))))
            || ($mode === 'suspended' && (!$ended || !$cutoff || $cutoff->isFuture() || $cutoff->isBefore($ended)))
            || ($data['state'] === 'blocked' && $mode !== 'blocked')
            || ($data['state'] === 'exception' && $mode !== 'active')
            || ($data['state'] === 'activation_required' && ($mode !== 'suspended' || $covered !== null))) {
            throw new CommercialFailure('invalid_core_response');
        }
        $until = min($until, $verified->addSeconds(30), CarbonImmutable::now()->addSeconds(30));
        if ($mode === 'active') $until = min($until, $covered);
        if ($mode === 'grace') $until = min($until, $grace);
        if ($account->core_owner_revision !== $account->owner_revision) {
            CommercialCheckoutAttempt::where('commercial_account_id', $account->id)
                ->where('owner_revision', '<', $account->owner_revision)->whereIn('state', self::OPEN)
                ->update(['state' => 'expired']);
        }
        $suspended = $account->accrual_suspended_at;
        // A conflicting projection cannot move an established cutoff or reopen grace.
        if ($suspended && ($mode === 'grace' || ($mode === 'suspended' && !$cutoff->equalTo($suspended)))) {
            throw new CommercialFailure('invalid_core_response');
        }
        $previousDeadline = $account->grace_until ?? $account->covered_until;
        $gap = $mode === 'active' && $previousDeadline && !$previousDeadline->isFuture()
            && $started && $started->isAfter($previousDeadline);
        if ($mode === 'suspended') {
            $suspended = $cutoff;
            app(HistoricalPortfolio::class)->freeze($account, $cutoff);
        } elseif ($gap && !$suspended) {
            // A renewal may be discovered after the interruption. Preserve the effective cutoff.
            $suspended = $previousDeadline;
            app(HistoricalPortfolio::class)->freeze($account, $previousDeadline);
        }
        $resume = $mode === 'active' && $suspended && !$account->accrual_resume_requested_at;
        $guard = $account->history_guard_started_at;
        if (in_array($mode, ['active','grace'], true)) $guard ??= now();
        $account->update(['core_account_id' => $data['account_id'], 'core_organization_id' => $data['organization_id'],
            'core_owner_revision' => $account->owner_revision, 'state' => $data['state'], 'policy_state' => $mode,
            'covered_until' => $data['state'] === 'activation_required' ? null
                : ($covered ?? (in_array($mode, ['pending','unknown','grace','suspended'], true) ? $account->covered_until : null)),
            'coverage_ended_at' => $ended ?? (in_array($mode, ['pending','unknown'], true) ? $account->coverage_ended_at : null),
            'grace_until' => $grace ?? (in_array($mode, ['pending','unknown'], true) ? $account->grace_until : null),
            'suspension_at' => $cutoff ?? $account->suspension_at,
            'verified_at' => $verified, 'valid_until' => $until, 'last_error' => null,
            'history_guard_started_at' => $guard, 'accrual_suspended_at' => $suspended,
            'accrual_resume_requested_at' => $resume ? now() : $account->accrual_resume_requested_at,
            'accrual_resume_cursor' => $resume ? 0 : $account->accrual_resume_cursor,
            'reconciliation_required_at' => $resume ? now() : $account->reconciliation_required_at,
            'reconciliation_confirmed_at' => $resume ? null : $account->reconciliation_confirmed_at]);
    }
}
