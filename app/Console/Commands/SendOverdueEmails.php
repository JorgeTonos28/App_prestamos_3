<?php

namespace App\Console\Commands;

use App\Models\Loan;
use App\Services\ArrearsCalculator;
use App\Mail\OverdueLoanMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class SendOverdueEmails extends Command
{
    use \App\Tenancy\RequiresTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'loans:send-overdue-emails';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sends email notifications to clients with overdue loans';

    /**
     * Execute the console command.
     */
    public function handle(ArrearsCalculator $calculator)
    {
        if (!$this->hasRequiredTenant()) return self::FAILURE;
        if (!$this->canWriteCommercially()) return self::SUCCESS;
        $this->info('Starting overdue email check...');

        $activeLoans = Loan::where('status', 'active')
            ->where('is_archived', false)
            ->with('client', 'ledgerEntries')
            ->get();
        $count = 0;

        foreach ($activeLoans as $loan) {
            $arrears = $calculator->calculate($loan);

            if ($arrears['amount'] > 0) {
                // Client must have an email
                if ($loan->client && $loan->client->email) {

                    try {
                        if (config('tenancy.enabled')) {
                            \App\Jobs\DeliverTenantEmail::dispatch(app(\App\Tenancy\TenantContext::class)->requireId(), 'overdue', $loan->id)->afterCommit();
                        } else {
                            Mail::to($loan->client->email)->queue(new OverdueLoanMail($loan, $arrears));
                        }
                        $count++;
                    } catch (\Exception $e) {
                        Log::error('Failed to queue overdue email.', ['loan_id' => $loan->id, 'exception_type' => $e::class]);
                    }
                }
            }
        }

        $this->info("Finished. Queued $count emails.");
    }
}
