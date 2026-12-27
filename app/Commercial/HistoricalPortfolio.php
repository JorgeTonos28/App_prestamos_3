<?php

namespace App\Commercial;

use App\Models\Client;
use App\Models\Loan;
use App\Models\LoanLedgerEntry;
use App\Models\Payment;
use App\Models\TenantCommercialAccount;
use App\Services\ArrearsCalculator;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class HistoricalPortfolio
{
    private const FIELDS = [
        'clients' => ['id','client_code','document_type','national_id','first_name','last_name','phone','email','address','notes','status','created_at','updated_at','deleted_at'],
        'loans' => ['id','client_id','code','status','start_date','maturity_date','modality','interest_mode','interest_base','monthly_rate','installment_amount','principal_initial','principal_outstanding','interest_accrued','fees_accrued','balance_total','legal_status','legal_entered_at','legal_fee_amount','legal_auto_enabled','legal_days_overdue_threshold','legal_entry_fee_amount',
            'legal_fee_enabled','legal_fee_financed','enable_late_fees','late_fee_daily_amount','late_fee_grace_period',
            'last_accrual_date','next_due_date','cancellation_date','is_archived','archived_at','consolidated_into_loan_id','created_at','updated_at'],
        'payments' => ['id','loan_id','client_id','paid_at','amount','applied_interest','applied_principal','applied_fees','method','reference','notes','created_at'],
        'ledger' => ['id','loan_id','payment_id','triggered_by_payment_id','type','occurred_at','amount','principal_delta','interest_delta','fees_delta','balance_after','meta','created_at','updated_at'],
    ];

    // Called while the tenant and commercial account are locked, before continuity can write.
    public function freeze(TenantCommercialAccount $account, CarbonImmutable $cutoff): bool
    {
        $existing = DB::table('tenant_history_snapshots')->where('tenant_id', $account->tenant_id)
            ->where('cutoff_at', $cutoff->toDateTimeString())->first();
        if ($existing) return $existing->status === 'ready';
        $provable = $account->history_guard_started_at && !$account->history_guard_started_at->isAfter($cutoff)
            && (!$account->last_domain_write_at || $account->last_domain_write_at->isBefore($cutoff));
        if ($provable) {
            $provable = app(TenantContext::class)->run($account->tenant_id, fn () =>
                !Payment::where('paid_at', '>', $cutoff)->exists()
                && !LoanLedgerEntry::where('occurred_at', '>', $cutoff)->exists());
        }
        $id = DB::table('tenant_history_snapshots')->insertGetId(['tenant_id' => $account->tenant_id,
            'cutoff_at' => $cutoff->toDateTimeString(), 'status' => $provable ? 'ready' : 'unavailable', 'created_at' => now()]);
        if (!$provable) return false;

        app(TenantContext::class)->run($account->tenant_id, function () use ($id, $cutoff) {
            $this->copy($id, 'clients', Client::withTrashed()->orderBy('id')->cursor());
            $this->copy($id, 'payments', Payment::orderBy('id')->cursor());
            $this->copy($id, 'ledger', LoanLedgerEntry::orderBy('id')->cursor());
            foreach (Loan::with('client')->orderBy('id')->cursor() as $loan) {
                $data = $this->fields('loans', $loan);
                $data['arrears'] = app(ArrearsCalculator::class)->calculate($loan, Carbon::parse($cutoff));
                $this->insert($id, 'loans', $loan->id, $data);
                if ($loan->client) {
                    $content = app(\App\Services\LegalContractRenderer::class)->render($loan, $cutoff);
                    $this->insert($id, 'contracts', $loan->id, ['id' => $loan->id, 'content' => $content]);
                }
            }
        });
        return true;
    }

    private function fields(string $kind, Model $model): array
    {
        $values = array_intersect_key($model->getAttributes(), array_flip(self::FIELDS[$kind]));
        foreach (['monthly_rate','installment_amount','principal_initial','principal_outstanding','interest_accrued',
            'fees_accrued','balance_total','legal_fee_amount','legal_entry_fee_amount','late_fee_daily_amount','amount','applied_interest','applied_principal',
            'applied_fees','principal_delta','interest_delta','fees_delta','balance_after'] as $field) {
            if (array_key_exists($field, $values) && $values[$field] !== null) {
                $values[$field] = (string) $model->getAttribute($field);
            }
        }
        return $values;
    }

    private function copy(int $snapshot, string $kind, iterable $models): void
    {
        foreach ($models as $model) $this->insert($snapshot, $kind, $model->id, $this->fields($kind, $model));
    }

    private function insert(int $snapshot, string $kind, int $id, array $data): void
    {
        DB::table('tenant_history_items')->insert(['snapshot_id' => $snapshot, 'kind' => $kind,
            'original_id' => $id, 'payload' => json_encode($data, JSON_THROW_ON_ERROR)]);
    }

    public function snapshot(int $tenant, CarbonImmutable $cutoff): int
    {
        $id = DB::table('tenant_history_snapshots')->where('tenant_id', $tenant)
            ->where('cutoff_at', $cutoff->toDateTimeString())->where('status', 'ready')->value('id');
        if (!$id) throw new CommercialWriteDenied('history_unavailable');
        return (int) $id;
    }

    public function records(int $snapshot, string $kind, ?int $id = null): array
    {
        abort_unless(in_array($kind, ['clients','loans','payments','ledger','contracts'], true), 404);
        $query = DB::table('tenant_history_items')->where('snapshot_id', $snapshot)->where('kind', $kind);
        if ($id !== null) $query->where('original_id', $id);
        return $query->orderBy('original_id')->pluck('payload')->map(fn ($json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR))->all();
    }
}
