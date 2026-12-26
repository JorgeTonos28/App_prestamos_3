<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

class TenantRelations
{
    public static function validate(Model $model, int $tenant): void
    {
        $references = [
            'loans' => ['client_id' => 'clients', 'consolidated_into_loan_id' => 'loans'],
            'payments' => ['loan_id' => 'loans', 'client_id' => 'clients'],
            'loan_ledger_entries' => ['loan_id' => 'loans', 'payment_id' => 'payments', 'triggered_by_payment_id' => 'payments'],
            'loan_refinances' => ['client_id' => 'clients', 'new_loan_id' => 'loans', 'old_loan_id' => 'loans'],
            'loan_adjustments' => ['loan_id' => 'loans'],
            'sms_notifications' => ['client_id' => 'clients', 'loan_id' => 'loans'],
        ][$model->getTable()] ?? [];
        foreach ($references as $field => $table) {
            if ($model->{$field} !== null && ! DB::table($table)->where('id', $model->{$field})->where('tenant_id', $tenant)->exists()) {
                throw new LogicException('Invalid tenant relationship: '.$field);
            }
        }
        if ($model->getTable() === 'loans' && $model->consolidated_into_loan_id !== null) {
            if ((int) $model->consolidated_into_loan_id === (int) $model->id
                || ! DB::table('loans')->where('id', $model->consolidated_into_loan_id)
                    ->where('tenant_id', $tenant)->where('client_id', $model->client_id)->exists()) {
                throw new LogicException('Consolidation client mismatch.');
            }
        }
        if (in_array($model->getTable(), ['payments', 'sms_notifications'], true) && $model->loan_id && $model->client_id
            && ! DB::table('loans')->where('id', $model->loan_id)->where('client_id', $model->client_id)->exists()) {
            throw new LogicException('Loan and client do not match.');
        }
        if ($model->getTable() === 'loan_ledger_entries') {
            foreach (['payment_id', 'triggered_by_payment_id'] as $field) {
                if ($model->{$field} && ! DB::table('payments')->where('id', $model->{$field})->where('loan_id', $model->loan_id)->exists()) {
                    throw new LogicException('Payment does not belong to loan.');
                }
            }
        }
        if ($model->getTable() === 'loan_refinances') {
            foreach (['new_loan_id', 'old_loan_id'] as $field) {
                if (! DB::table('loans')->where('id', $model->{$field})->where('client_id', $model->client_id)->exists()) {
                    throw new LogicException('Refinance client mismatch.');
                }
            }
        }
    }
}
