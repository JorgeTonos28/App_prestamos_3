<?php

namespace App\Console\Commands;

use App\Commercial\CommercialFailure;
use App\Commercial\WorkspaceCommercialService;
use App\Models\PlatformOperator;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;

class RequestCommercialOwnerRecovery extends Command
{
    protected $signature = 'platform:recover-commercial-owner {tenant} {operator} {target} {reference} {--apply}';
    protected $description = 'Request an audited local commercial-owner recovery for an orphaned binding';

    public function handle(WorkspaceCommercialService $service): int
    {
        if (!app()->environment('local', 'testing')) return self::FAILURE;
        $reference = $this->argument('reference');
        if (!is_string($reference) || !preg_match('/^[A-Za-z0-9._-]{3,120}$/D', $reference)) return self::INVALID;
        $tenant = Tenant::where('public_id', $this->argument('tenant'))->first();
        $operator = User::where('caona_user_id', $this->argument('operator'))->first();
        $target = User::where('caona_user_id', $this->argument('target'))->first();
        if (!$tenant || !$operator?->isFederated() || !$target?->isFederated()
            || !PlatformOperator::where('user_id', $operator->id)->where('active', true)->exists()) return self::FAILURE;
        if (!$this->option('apply')) {
            $this->info('Dry run. Apply creates a pending request that the target must reconcile with Core.');
            return self::SUCCESS;
        }
        try {
            $service->requestRecovery($tenant, $operator, $target->id, $reference);
            $this->info('Recovery requested. The target must confirm through Presto.');
            return self::SUCCESS;
        } catch (CommercialFailure) {
            $this->error('Recovery was not requested. Review the existing binding and memberships.');
            return self::FAILURE;
        }
    }
}
