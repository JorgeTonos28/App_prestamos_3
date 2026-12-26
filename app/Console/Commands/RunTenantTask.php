<?php
namespace App\Console\Commands;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class RunTenantTask extends Command
{
    protected $signature = 'tenants:run {task}';
    protected $description = 'Run an approved scheduled task in each active tenant context';
    private const TASKS = ['loans:daily-accrual', 'loans:update-legal-status', 'loans:send-overdue-emails',
        'loans:send-overdue-sms', 'loans:send-admin-status-summary'];

    public function handle(TenantContext $context): int
    {
        $task = $this->argument('task');
        if (!in_array($task, self::TASKS, true)) return self::FAILURE;
        if (!config('tenancy.enabled')) return Artisan::call($task);
        $failed = false;
        Tenant::where('status', 'active')->eachById(function (Tenant $tenant) use ($context, $task, &$failed) {
            try {
                if ($context->run($tenant->id, fn () => Artisan::call($task)) !== 0) $failed = true;
            } catch (\Throwable $e) {
                $failed = true;
                Log::error('Tenant task failed', ['tenant_id' => $tenant->id, 'task' => $task, 'exception' => get_class($e)]);
            }
        });
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
