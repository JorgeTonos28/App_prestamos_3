<?php

namespace App\Console\Commands;

use App\Identity\TenantInvitations;
use Illuminate\Console\Command;

class ExpireTenantInvitations extends Command
{
    protected $signature = 'invitations:expire';
    protected $description = 'Expire pending portfolio invitations and audit the transition';

    public function handle(TenantInvitations $invitations): int
    {
        if (config('caona.enabled')) $invitations->expireAll();
        return self::SUCCESS;
    }
}