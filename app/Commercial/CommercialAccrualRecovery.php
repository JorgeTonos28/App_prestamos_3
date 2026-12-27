<?php

namespace App\Commercial;

use App\Models\Loan;
use App\Models\TenantCommercialAccount;
use App\Services\LegalStatusService;
use App\Services\PaymentService;
use App\Tenancy\TenantContext;

class CommercialAccrualRecovery
{
    public function __construct(private CommercialAccess $access, private PaymentService $payments,
        private LegalStatusService $legal, private CommercialAudit $audit) {}

    // Each cursor advance commits with the financial entries for that loan.
    public function resume(int $tenant, int $limit = 100): int
    {
        return app(TenantContext::class)->run($tenant, function () use ($tenant, $limit) {
            $this->access->assertWritable($tenant);
            $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', 'sandbox')->firstOrFail();
            if (!$account->accrual_resume_requested_at) return 0;
            $ids = Loan::whereIn('status', ['active', 'under_adjustment'])->whereNull('consolidated_into_loan_id')
                ->where('id', '>', $account->accrual_resume_cursor)->orderBy('id')->limit($limit)->pluck('id');
            $count = 0;
            foreach ($ids as $id) {
                $this->access->run($tenant, function () use ($tenant, $id, &$count) {
                    $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', 'sandbox')->firstOrFail();
                    if (!$account->accrual_resume_requested_at || $account->accrual_resume_cursor >= $id) return;
                    $loan = Loan::whereKey($id)->lockForUpdate()->first();
                    if ($loan && in_array($loan->status, ['active', 'under_adjustment'], true) && $loan->consolidated_into_loan_id === null) {
                        $this->payments->postAccrualsThroughDueDates($loan, now()->startOfDay());
                        $this->legal->moveToLegalIfNeeded($loan->fresh(), now()->startOfDay());
                        $this->legal->ensureLegalEntryFeeExists($loan->fresh(), now()->startOfDay());
                    }
                    $account->update(['accrual_resume_cursor' => $id]);
                    $count++;
                });
            }
            if ($ids->count() < $limit) {
                $this->access->run($tenant, function () use ($tenant) {
                    $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', 'sandbox')->firstOrFail();
                    if (!$account->accrual_resume_requested_at) return;
                    // Another worker may have advanced the cursor while this batch was running.
                    if (Loan::whereIn('status', ['active', 'under_adjustment'])->whereNull('consolidated_into_loan_id')
                        ->where('id', '>', $account->accrual_resume_cursor)->exists()) return;
                    $account->update(['accrual_resume_requested_at' => null, 'accrual_suspended_at' => null,
                        'accrual_resumed_at' => now(), 'accrual_resume_cursor' => 0]);
                    $this->audit->record('accrual.resumed', $tenant);
                });
            }
            return $count;
        });
    }
}
