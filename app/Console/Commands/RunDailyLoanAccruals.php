<?php

namespace App\Console\Commands;

use App\Models\Loan;
use App\Services\LegalStatusService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RunDailyLoanAccruals extends Command
{
    use \App\Tenancy\RequiresTenant;

    protected $signature = 'loans:daily-accrual';

    protected $description = 'Runs daily accrual posting and legal-status consistency checks for active loans.';

    public function handle(LegalStatusService $legalStatusService, PaymentService $paymentService): int
    {
        if (!$this->hasRequiredTenant()) return self::FAILURE;
        if (!$this->canContinueFinancially()) return self::SUCCESS;
        $asOf = Carbon::now()->startOfDay();

        $this->info("Running daily loan consistency checks as of {$asOf->toDateString()}...");

        $processed = 0;

        Loan::query()
            ->where('status', 'active')
            ->whereNull('consolidated_into_loan_id')
            ->chunkById(200, function ($loans) use ($asOf, $legalStatusService, $paymentService, &$processed) {
                foreach ($loans as $loan) {
                    try {
                        app(\App\Commercial\CommercialAccess::class)->runInternal(
                            app(\App\Tenancy\TenantContext::class)->requireId(), 'continuity',
                            function () use ($paymentService, $legalStatusService, $loan, $asOf) {
                                $paymentService->postAccrualsThroughDueDates($loan->fresh(), $asOf);
                                $legalStatusService->moveToLegalIfNeeded($loan->fresh(), $asOf);
                                $legalStatusService->ensureLegalEntryFeeExists($loan->fresh(), $asOf);
                            });

                        $processed++;
                    } catch (\Throwable $e) {
                        Log::error('Daily accrual failed for loan.', [
                            'loan_id' => $loan->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $this->info("Completed daily accruals. Processed {$processed} loans.");

        return Command::SUCCESS;
    }
}
