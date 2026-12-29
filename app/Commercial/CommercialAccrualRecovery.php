<?php

namespace App\Commercial;

use App\Models\Loan;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Services\LegalStatusService;
use App\Services\PaymentService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CommercialAccrualRecovery
{
    public function __construct(private CommercialAccess $access, private PaymentService $payments,
        private LegalStatusService $legal, private CommercialAudit $audit) {}

    public function resume(int $tenant, int $limit = 100): int
    {
        return app(TenantContext::class)->run($tenant, function () use ($tenant, $limit) {
            if ($this->access->decision($tenant) !== 'reactivating') return 0;
            $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', \App\Commercial\CommercialEnvironment::value())->firstOrFail();
            if (!$account->accrual_resume_requested_at) return 0;
            $asOf = $account->accrual_resume_requested_at->startOfDay();
            $ids = Loan::where('id', '>', $account->accrual_resume_cursor)->orderBy('id')
                ->limit(max(1, min(1000, $limit)))->pluck('id');
            $count = 0;
            foreach ($ids as $id) {
                $this->access->runInternal($tenant, 'recovery', function () use ($tenant, $id, $asOf, &$count) {
                    $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', \App\Commercial\CommercialEnvironment::value())->firstOrFail();
                    if (!$account->accrual_resume_requested_at || $account->accrual_resume_cursor >= $id) return;
                    $loan = Loan::whereKey($id)->lockForUpdate()->firstOrFail();
                    if ($loan->status === 'active' && $loan->consolidated_into_loan_id === null) {
                        $this->payments->postAccrualsThroughDueDates($loan, Carbon::parse($asOf));
                        $this->legal->moveToLegalIfNeeded($loan->fresh(), Carbon::parse($asOf));
                        $this->legal->ensureLegalEntryFeeExists($loan->fresh(), Carbon::parse($asOf));
                    }
                    $this->verifyLedger($loan->fresh());
                    $account->update(['accrual_resume_cursor' => $id]);
                    $count++;
                });
            }
            $this->finish($tenant, $asOf);
            return $count;
        });
    }

    private function finish(int $tenant, $asOf): void
    {
        DB::transaction(function () use ($tenant, $asOf) {
            Tenant::whereKey($tenant)->lockForUpdate()->firstOrFail();
            $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', \App\Commercial\CommercialEnvironment::value())->lockForUpdate()->firstOrFail();
            if ($this->access->decision($tenant, false) !== 'reactivating') return;
            if (Loan::where('id', '>', $account->accrual_resume_cursor)->exists()) return;
            if (now()->startOfDay()->isAfter($asOf)) {
                $account->update(['accrual_resume_cursor' => 0, 'accrual_resume_requested_at' => now()]);
                $this->audit->record('accrual.next_day_batch', $tenant);
                return;
            }
            $account->update(['accrual_resume_requested_at' => null, 'accrual_suspended_at' => null,
                'suspension_at' => null, 'accrual_resumed_at' => now(), 'accrual_resume_cursor' => 0]);
            $this->audit->record('accrual.resumed', $tenant);
        }, 3);
    }

    // Compare integer cents without changing any financial records.
    private function verifyLedger(Loan $loan): void
    {
        $entries = $loan->ledgerEntries()->get();
        $opening = $entries->contains('type', 'disbursement') ? 0 : $this->cents($loan->principal_initial);
        // Existing legal entries can be backdated. The engine records either posting-order
        // balances or effective-date balances after an explicit payment replay.
        $effective = $posting = $opening;
        $effectiveBalances = [];
        foreach ($entries as $entry) {
            $effective += $this->delta($entry);
            $effectiveBalances[$entry->id] = $effective;
        }
        foreach ($entries->sortBy('id') as $entry) {
            $posting += $this->delta($entry);
            $stored = $this->cents($entry->balance_after);
            if ($stored !== $posting && $stored !== $effectiveBalances[$entry->id]) {
                throw new CommercialWriteDenied('ledger_mismatch');
            }
        }
        if ($effective !== $this->cents($loan->balance_total)) throw new CommercialWriteDenied('ledger_mismatch');
    }

    private function delta($entry): int
    {
        return $this->cents($entry->principal_delta) + $this->cents($entry->interest_delta) + $this->cents($entry->fees_delta);
    }

    private function cents($value): int
    {
        $value = (string) ($value ?? '0');
        if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $value, $parts)) throw new CommercialWriteDenied('invalid_decimal');
        $cents = (int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0');
        return $parts[1] === '-' ? -$cents : $cents;
    }
}
