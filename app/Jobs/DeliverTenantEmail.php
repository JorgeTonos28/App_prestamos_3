<?php

namespace App\Jobs;

use App\Mail\AdminLoanStatusSummaryMail;
use App\Mail\OverdueLoanMail;
use App\Models\Loan;
use App\Models\Setting;
use App\Models\Tenant;
use App\Services\ArrearsCalculator;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

class DeliverTenantEmail implements ShouldQueue
{
    use Dispatchable, Queueable;

    // A transport failure can be ambiguous. Reconcile before retrying manually.
    public int $tries = 1;

    public ?int $queuedAt = null;

    public function __construct(public readonly int $tenantId, public readonly string $kind, public readonly ?int $loanId = null)
    {
        $this->queuedAt = now()->timestamp;
    }

    public function handle(TenantContext $context, ArrearsCalculator $calculator): void
    {
        if (!config('tenancy.enabled') || !Tenant::whereKey($this->tenantId)->where('status', 'active')->exists()) return;

        $context->run($this->tenantId, function () use ($calculator) {
            try {
                app(\App\Commercial\CommercialAccess::class)->assertQueuedMessaging($this->tenantId, $this->queuedAt);
            } catch (\App\Commercial\CommercialWriteDenied) {
                return;
            }
            if ($this->kind === 'overdue') {
                $loan = Loan::with(['client', 'ledgerEntries'])->where('status', 'active')
                    ->where('is_archived', false)->find($this->loanId);
                if (!$loan?->client?->email) return;
                $arrears = $calculator->calculate($loan);
                if (($arrears['amount'] ?? 0) > 0) {
                    try {
                        app(\App\Commercial\CommercialAccess::class)->assertQueuedMessaging($this->tenantId, $this->queuedAt);
                    } catch (\App\Commercial\CommercialWriteDenied) { return; }
                    Mail::to($loan->client->email)->sendNow(new OverdueLoanMail($loan, $arrears));
                }
                return;
            }

            if ($this->kind !== 'summary') throw new InvalidArgumentException('Unknown notification kind.');
            $email = Setting::where('key', 'admin_notification_email')->value('value');
            if (!$email) return;

            $overdue = [];
            $legal = [];
            $loans = Loan::where('status', 'active')->where('is_archived', false)->with(['client', 'ledgerEntries'])->get();
            foreach ($loans as $loan) {
                $arrears = $calculator->calculate($loan);
                $name = $loan->client ? $loan->client->first_name.' '.$loan->client->last_name : 'Cliente desconocido';
                if (($arrears['amount'] ?? 0) > 0) {
                    $overdue[] = ['code' => $loan->code, 'client' => $name, 'days' => $arrears['days'] ?? 0,
                        'amount' => (float) ($arrears['display_amount'] ?? $arrears['amount']), 'balance' => (float) $loan->balance_total];
                }
                if ($loan->legal_status) {
                    $legal[] = ['code' => $loan->code, 'client' => $name,
                        'entered_at' => $loan->legal_entered_at?->format('Y-m-d') ?? 'N/A',
                        'legal_fees' => (float) $loan->ledgerEntries->where('type', 'legal_fee')->sum('amount'),
                        'balance' => (float) $loan->balance_total];
                }
            }
            try {
                app(\App\Commercial\CommercialAccess::class)->assertQueuedMessaging($this->tenantId, $this->queuedAt);
            } catch (\App\Commercial\CommercialWriteDenied) { return; }
            Mail::to($email)->sendNow(new AdminLoanStatusSummaryMail($overdue, $legal));
        });
    }
}
