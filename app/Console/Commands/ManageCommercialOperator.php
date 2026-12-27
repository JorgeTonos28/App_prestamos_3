<?php

namespace App\Console\Commands;

use App\Commercial\CommercialAudit;
use App\Models\PlatformOperator;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ManageCommercialOperator extends Command
{
    protected $signature = 'platform:commercial-operator {user} {reference} {--revoke} {--apply}';
    protected $description = 'Prepare an explicitly authorized local commercial operator';

    public function handle(CommercialAudit $audit): int
    {
        if (!app()->environment('local', 'testing')) return self::FAILURE;
        $reference = $this->argument('reference');
        if (!is_string($reference) || !preg_match('/^[A-Za-z0-9._-]{3,120}$/D', $reference)) return self::INVALID;
        $user = User::where('caona_user_id', $this->argument('user'))->first();
        if (!$user?->isFederated()) return self::FAILURE;
        if (!$this->option('apply')) {
            $this->info('Dry-run. No permissions were changed.');
            return self::SUCCESS;
        }
        DB::transaction(function () use ($user, $reference, $audit) {
            $active = !$this->option('revoke');
            PlatformOperator::updateOrCreate(['user_id' => $user->id],
                ['active' => $active, 'authorization_ref' => $reference]);
            $audit->record($active ? 'platform.operator_granted' : 'platform.operator_revoked',
                actor: null, details: ['reference' => $reference, 'target_user_id' => $user->id]);
        });
        $this->info('Local commercial operator updated.');
        return self::SUCCESS;
    }
}
