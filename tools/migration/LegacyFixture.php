<?php

// Synthetic legacy installation. This file is invoked only by the guarded lab.
use Illuminate\Support\Facades\DB;

final class LegacyFixture
{
    public static function seed(string $root): void
    {
        $date = '2025-03-15 10:00:00';
        foreach ([41 => 'Synthetic owner', 42 => 'Historical operator'] as $id => $name) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => "user$id@example.invalid",
                'email_verified_at' => $date, 'password' => password_hash('synthetic-owner-proof', PASSWORD_BCRYPT, ['cost' => 4]),
                'remember_token' => 'synthetic-obsolete', 'created_at' => $date, 'updated_at' => $date]);
        }
        foreach ([11, 12] as $id) {
            DB::table('clients')->insert(['id' => $id, 'national_id' => "TEST-$id", 'client_code' => "C-$id",
                'first_name' => 'Synthetic', 'last_name' => "Client $id", 'status' => 'active',
                'deleted_at' => $id === 12 ? $date : null, 'created_at' => $date, 'updated_at' => $date]);
        }
        // Monetary values are integer cents here. The stored legacy amounts are decimal values.
        $loans = [
            101 => [11, 'closed_refinanced', 100000, 0, 0, 0],
            102 => [11, 'active', 112000, 109100, 0, 0],
            103 => [11, 'defaulted', 200000, 187000, 0, 0],
            104 => [12, 'cancelled', 50000, 0, 0, 0],
            105 => [11, 'under_adjustment', 30000, 30500, 0, 0],
        ];
        foreach ($loans as $id => [$client, $status, $initial, $principal, $interest, $fees]) {
            DB::table('loans')->insert(['id' => $id, 'client_id' => $client, 'code' => "L-$id", 'status' => $status,
                'start_date' => '2025-01-01', 'modality' => 'monthly', 'monthly_rate' => '5.00',
                'installment_amount' => '100.00', 'principal_initial' => self::money($initial),
                'principal_outstanding' => self::money($principal), 'interest_accrued' => self::money($interest),
                'fees_accrued' => self::money($fees), 'balance_total' => self::money($principal + $interest + $fees),
                'last_accrual_date' => '2025-03-14', 'next_due_date' => '2025-04-01',
                'legal_status' => in_array($id, [102, 103], true), 'legal_entered_at' => in_array($id, [102, 103], true) ? '2025-03-01' : null,
                'legal_fee_amount' => $id === 102 ? '15.00' : ($id === 103 ? '10.00' : '0.00'),
                'enable_late_fees' => $id === 103, 'late_fee_daily_amount' => $id === 103 ? '10.00' : null,
                'is_archived' => $id === 104, 'archived_at' => $id === 104 ? $date : null,
                'cancellation_date' => $id === 104 ? '2025-03-15' : null,
                'created_at' => $date, 'updated_at' => $date]);
        }
        DB::table('loans')->where('id', 101)->update(['consolidated_into_loan_id' => 102]);
        foreach ([201 => [101, 11, 112000, 100000, 10000, 2000], 202 => [102, 11, 10000, 2900, 5600, 1500],
            203 => [103, 11, 25000, 13000, 9000, 3000], 204 => [104, 12, 50000, 50000, 0, 0]] as $id => [$loan, $client, $amount, $principal, $interest, $fees]) {
            DB::table('payments')->insert(['id' => $id, 'loan_id' => $loan, 'client_id' => $client,
                'paid_at' => '2025-03-10 09:00:00', 'amount' => self::money($amount), 'method' => 'transfer',
                'reference' => "synthetic-payment-$id", 'applied_principal' => self::money($principal),
                'applied_interest' => self::money($interest), 'applied_fees' => self::money($fees),
                'created_at' => $date, 'updated_at' => $date]);
        }
        $entries = [
            [101,'disbursement',100000,0,0,null], [101,'interest_accrual',0,10000,0,null],
            [101,'fee_accrual',0,0,2000,null], [101,'refinance_payoff',-100000,-10000,-2000,201],
            [102,'disbursement',112000,0,0,null], [102,'interest_accrual',0,5600,0,null],
            [102,'legal_fee',0,0,1500,null], [102,'payment',-2900,-5600,-1500,202],
            [103,'disbursement',200000,0,0,null], [103,'interest_accrual',0,9000,0,null],
            [103,'fee_accrual',0,0,2000,null], [103,'legal_fee',0,0,1000,null], [103,'payment',-13000,-9000,-3000,203],
            [104,'disbursement',50000,0,0,null], [104,'payment',-50000,0,0,204],
            [105,'disbursement',30000,0,0,null], [105,'adjustment',500,0,0,null],
        ];
        foreach ($entries as $i => [$loan, $type, $principal, $interest, $fees, $payment]) {
            $meta = match ($type) {
                'interest_accrual' => ['days' => 30, 'from' => '2025-02-08', 'to' => '2025-03-10', 'accrual_context' => 'cutoff'],
                'fee_accrual' => ['late_fee_days' => 2, 'late_fee_total_days' => 2, 'daily_amount' => 10,
                    'as_of' => '2025-03-10', 'late_fee_date' => '2025-03-10', 'first_unpaid_due_date' => '2025-03-01'],
                'legal_fee' => ['reason' => 'legal_entry', 'auto_created' => true],
                default => null,
            };
            DB::table('loan_ledger_entries')->insert(['id' => 501 + $i, 'loan_id' => $loan, 'type' => $type,
                'occurred_at' => '2025-03-10 09:00:00', 'amount' => self::money($principal + $interest + $fees),
                'principal_delta' => self::money($principal), 'interest_delta' => self::money($interest),
                'fees_delta' => self::money($fees), 'payment_id' => $payment,
                'meta' => $meta ? json_encode($meta, JSON_THROW_ON_ERROR) : null, 'created_at' => $date, 'updated_at' => $date]);
        }
        DB::table('loan_ledger_entries')->where('id', 512)->update(['triggered_by_payment_id' => 203]);
        DB::table('loan_refinances')->insert(['id' => 601, 'client_id' => 11, 'old_loan_id' => 101,
            'new_loan_id' => 102, 'payoff_amount' => '1120.00', 'created_at' => $date, 'updated_at' => $date]);
        DB::table('loan_adjustments')->insert(['id' => 701, 'loan_id' => 105, 'opened_by' => 41,
            'reason' => 'Synthetic adjustment', 'snapshot' => '{"principal":"300.00"}', 'opened_at' => $date,
            'created_at' => $date, 'updated_at' => $date]);
        DB::table('sms_notifications')->insert(['id' => 801, 'client_id' => 11, 'loan_id' => 102,
            'sent_by_user_id' => 41, 'phone' => '0000000000', 'message' => 'Synthetic message', 'provider' => 'labsmobile',
            'provider_subid' => 'synthetic-801', 'status' => 'delivered', 'notification_date' => '2025-03-15',
            'credits_used' => '1.2500', 'estimated_cost' => '0.0125',
            'created_at' => $date, 'updated_at' => $date]);
        DB::table('sms_notifications')->insert(['id' => 802, 'client_id' => 12, 'loan_id' => null,
            'sent_by_user_id' => null, 'phone' => '0000000001', 'message' => 'Synthetic historical message',
            'provider' => 'labsmobile', 'provider_subid' => 'synthetic-802', 'status' => 'delivered',
            'notification_date' => '2025-03-15', 'created_at' => $date, 'updated_at' => $date]);
        foreach (['app_name' => 'Synthetic legacy', 'global_late_fee_daily_amount' => '5.00',
            'logo_path' => '/storage/settings/legacy-logo.png', 'legal_contract_template' => 'Synthetic {loan_code} {client_name} {loan_amount} {today_date}',
            'labsmobile_api_key' => 'synthetic-quarantined'] as $key => $value) {
            DB::table('settings')->insert(['key' => $key, 'value' => $value, 'created_at' => $date, 'updated_at' => $date]);
        }
        DB::table('sessions')->insert(['id' => 'synthetic-old-session', 'user_id' => 41, 'payload' => 'synthetic', 'last_activity' => 1]);
        DB::table('password_reset_tokens')->insert(['email' => 'user41@example.invalid', 'token' => 'synthetic-old-token', 'created_at' => $date]);
        $path = $root.'/legacy/assets/public/settings';
        if (!is_dir($path)) mkdir($path, 0700, true);
        file_put_contents($path.'/legacy-logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3l8AAAAASUVORK5CYII='));
    }

    private static function money(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100);
    }
}
