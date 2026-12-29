<?php

namespace App\Console\Commands;

use App\Commercial\CommercialAccess;
use App\Commercial\CommercialAccrualRecovery;
use App\Commercial\CommercialWriteDenied;
use App\Models\TenantCommercialAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ResumeCommercialAccruals extends Command
{
    protected $signature = 'commercial:resume-accruals';
    protected $description = 'Reconcile commercial status and resume authorized contractual accruals';

    public function handle(CommercialAccess $access, CommercialAccrualRecovery $recovery): int
    {
        if (config('commercial.enabled') !== true || $access->legacy()) return self::SUCCESS;
        if (!\App\Commercial\CommercialEnvironment::available()) return self::FAILURE;
        $failed = false;
        TenantCommercialAccount::where('environment', \App\Commercial\CommercialEnvironment::value())->whereNotNull('core_account_id')->eachById(function ($account) use ($access, $recovery, &$failed) {
            try {
                if ($access->decision($account->tenant_id) !== 'reactivating') return;
                $recovery->resume($account->tenant_id);
            } catch (CommercialWriteDenied) {
                // A suspended or unverified portfolio waits for a later pass.
            } catch (\Throwable $error) {
                $failed = true;
                Log::error('Commercial accrual recovery failed', ['tenant_id' => $account->tenant_id, 'exception' => $error::class]);
            }
        });
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
