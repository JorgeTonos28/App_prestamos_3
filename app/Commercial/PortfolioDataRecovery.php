<?php

namespace App\Commercial;

use App\Models\Client;
use App\Models\Loan;
use App\Models\LoanAdjustment;
use App\Models\LoanLedgerEntry;
use App\Models\LoanRefinance;
use App\Models\Payment;
use App\Models\PlatformOperator;
use App\Models\PortfolioDataRecoveryRequest;
use App\Models\SmsNotification;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Separate, one-use data portability authorization. Platform operators never receive the export.
class PortfolioDataRecovery
{
    public function __construct(private CommercialAudit $audit) {}

    private function reference(string $value): void
    {
        abort_unless(preg_match('/^[A-Za-z0-9._-]{3,120}$/D', $value), 422);
    }

    // Full exports require a current security decision. Refresh outside the transaction.
    private function verify(int $tenant, bool $refresh = true): void
    {
        abort_unless(config('commercial.enabled') === true, 403);
        if ($refresh) {
            $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', \App\Commercial\CommercialEnvironment::value())->first();
            if ($account && !app(CommercialPolicy::class)->fresh($account)) {
                app(WorkspaceCommercialService::class)->refreshOperationalProjection(Tenant::findOrFail($tenant));
            }
        }
        $mode = app(CommercialAccess::class)->decision($tenant, false);
        abort_unless(in_array($mode, ['suspended', 'archived', 'reactivating'], true), 403);
    }

    private function lockTenant(int $tenant): void
    {
        abort_unless(config('commercial.enabled') === true, 403);
        $row = Tenant::whereKey($tenant)->lockForUpdate()->firstOrFail();
        $this->verify($tenant, false);
        $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', \App\Commercial\CommercialEnvironment::value())->firstOrFail();
        abort_unless($row->status === 'active' && $account->state !== 'blocked'
            && $account->policy_state !== 'blocked' && $account->accrual_suspended_at, 403);
    }

    private function owner(int $tenant, User $actor): void
    {
        $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', \App\Commercial\CommercialEnvironment::value())->firstOrFail();
        abort_unless($actor->isFederated() && (int) $account->owner_user_id === (int) $actor->id
            && TenantMembership::where('tenant_id', $tenant)->where('user_id', $actor->id)
                ->where('role', 'owner')->where('status', 'active')->exists(), 403);
    }

    public function request(int $tenant, User $owner, string $reference, string $purpose): PortfolioDataRecoveryRequest
    {
        $this->reference($reference);
        abort_unless(in_array($purpose, ['portability','termination','support'], true), 422);
        $this->verify($tenant);
        return DB::transaction(function () use ($tenant, $owner, $reference, $purpose) {
            $this->lockTenant($tenant);
            $this->owner($tenant, $owner);
            abort_if(PortfolioDataRecoveryRequest::where('tenant_id', $tenant)
                ->whereIn('state', ['pending','approved'])->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })->exists(), 409);
            $request = PortfolioDataRecoveryRequest::create(['id' => (string) Str::ulid(), 'tenant_id' => $tenant,
                'owner_user_id' => $owner->id, 'reference' => $reference, 'purpose' => $purpose,
                'state' => 'pending', 'expires_at' => now()->addDay()]);
            $this->audit->record('data_recovery.requested', $tenant, $owner->id,
                ['reference' => $reference, 'request_id' => $request->id]);
            return $request;
        }, 3);
    }

    public function approve(string $id, User $operator, string $reference): void
    {
        $this->reference($reference);
        abort_unless($operator->isFederated() && PlatformOperator::where('user_id', $operator->id)
            ->where('active', true)->exists(), 403);
        $this->verify((int) PortfolioDataRecoveryRequest::findOrFail($id)->tenant_id);
        DB::transaction(function () use ($id, $operator, $reference) {
            abort_unless($operator->isFederated() && PlatformOperator::where('user_id', $operator->id)
                ->where('active', true)->exists(), 403);
            $request = PortfolioDataRecoveryRequest::findOrFail($id);
            $this->lockTenant($request->tenant_id);
            $request->refresh();
            abort_unless($request->state === 'pending' && $request->expires_at?->isFuture()
                && (int) $request->owner_user_id !== (int) $operator->id, 409);
            $this->owner($request->tenant_id, User::findOrFail($request->owner_user_id));
            $request->update(['state' => 'approved', 'operator_user_id' => $operator->id,
                'approval_reference' => $reference, 'approved_at' => now(), 'expires_at' => now()->addDay()]);
            $this->audit->record('data_recovery.approved', $request->tenant_id, $operator->id,
                ['reference' => $reference, 'request_id' => $id]);
        }, 3);
    }

    public function consume(int $tenant, string $id, User $owner): void
    {
        $this->verify($tenant);
        DB::transaction(function () use ($tenant, $id, $owner) {
            $this->lockTenant($tenant);
            $this->owner($tenant, $owner);
            $request = PortfolioDataRecoveryRequest::where('tenant_id', $tenant)->where('owner_user_id', $owner->id)
                ->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($request->state === 'approved' && $request->expires_at?->isFuture(), 409);
            abort_unless(PlatformOperator::where('user_id', $request->operator_user_id)->where('active', true)->exists(), 403);
            $request->update(['state' => 'consumed', 'consumed_at' => now()]);
            $this->audit->record('data_recovery.downloaded', $tenant, $owner->id, ['request_id' => $id]);
        }, 3);
    }

    // Called only after consume(). Stream a consistent tenant-scoped database read and bounded file chunks.
    public function stream(int $tenant, int $owner, string $requestId): void
    {
        $this->verify($tenant);
        app(TenantContext::class)->run($tenant, function () use ($tenant, $owner, $requestId) {
            DB::transaction(function () use ($tenant, $owner, $requestId) {
                $this->verify($tenant, false);
                $row = Tenant::findOrFail($tenant);
                $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', \App\Commercial\CommercialEnvironment::value())->firstOrFail();
                abort_unless($row->status === 'active' && $account->state !== 'blocked'
                    && $account->policy_state !== 'blocked' && $account->accrual_suspended_at, 403);
                $this->owner($tenant, User::findOrFail($owner));
                $grant = PortfolioDataRecoveryRequest::where('tenant_id', $tenant)->where('owner_user_id', $owner)
                    ->whereKey($requestId)->where('state', 'consumed')->firstOrFail();
                abort_unless(PlatformOperator::where('user_id', $grant->operator_user_id)->where('active', true)->exists(), 403);
                echo json_encode(['kind' => 'manifest', 'version' => 1, 'tenant_id' => $tenant], JSON_THROW_ON_ERROR)."\n";
                foreach ([
                    'clients' => Client::withTrashed(), 'loans' => Loan::query(), 'payments' => Payment::query(),
                    'ledger' => LoanLedgerEntry::query(), 'refinances' => LoanRefinance::query(),
                    'adjustments' => LoanAdjustment::query(), 'sms' => SmsNotification::query(),
                ] as $kind => $query) {
                    foreach ($query->orderBy('id')->cursor() as $record) {
                        echo json_encode(['kind' => $kind, 'record' => $record->toArray()],
                            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
                    }
                }
                foreach (TenantMembership::where('tenant_id', $tenant)->orderBy('id')->cursor() as $member) {
                    echo json_encode(['kind' => 'membership', 'record' => $member->toArray()], JSON_THROW_ON_ERROR)."\n";
                }
                foreach (DB::table('tenant_history_snapshots')->where('tenant_id', $tenant)->orderBy('id')->cursor() as $snapshot) {
                    echo json_encode(['kind' => 'history_snapshot', 'record' => $snapshot], JSON_THROW_ON_ERROR)."\n";
                    foreach (DB::table('tenant_history_items')->where('snapshot_id', $snapshot->id)->orderBy('id')->cursor() as $item) {
                        echo json_encode(['kind' => 'history_item', 'record' => $item], JSON_THROW_ON_ERROR)."\n";
                    }
                }
                foreach (TenantSettings::publicValues() as $key => $value) {
                    echo json_encode(['kind' => 'setting', 'key' => $key, 'value' => $value],
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
                }
                $disk = Storage::disk('local');
                $prefix = "tenants/{$tenant}/settings/";
                foreach ($disk->allFiles($prefix) as $path) {
                    if (!str_starts_with($path, $prefix) || str_contains($path, '..')) continue;
                    echo json_encode(['kind' => 'file', 'path' => substr($path, strlen($prefix)), 'size' => $disk->size($path)], JSON_THROW_ON_ERROR)."\n";
                    $handle = $disk->readStream($path);
                    if (!is_resource($handle)) throw new \RuntimeException('Recovery file unavailable.');
                    try {
                        $offset = 0;
                        while (!feof($handle)) {
                            $chunk = fread($handle, 24576);
                            if ($chunk === false) throw new \RuntimeException('Recovery file read failed.');
                            if ($chunk === '') break;
                            echo json_encode(['kind' => 'file_chunk', 'path' => substr($path, strlen($prefix)),
                                'offset' => $offset, 'base64' => base64_encode($chunk)], JSON_THROW_ON_ERROR)."\n";
                            $offset += strlen($chunk);
                        }
                    } finally { fclose($handle); }
                }
                echo json_encode(['kind' => 'complete'], JSON_THROW_ON_ERROR)."\n";
            });
        });
    }
}
