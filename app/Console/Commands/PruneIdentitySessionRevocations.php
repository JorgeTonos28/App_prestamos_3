<?php

namespace App\Console\Commands;

use App\Identity\LocalSessionRevocations;
use Illuminate\Console\Command;

class PruneIdentitySessionRevocations extends Command
{
    protected $signature = 'identity:prune-session-revocations';
    protected $description = 'Remove expired local identity session revocations';

    public function handle(LocalSessionRevocations $revocations): int
    {
        $revocations->prune();
        return self::SUCCESS;
    }
}
