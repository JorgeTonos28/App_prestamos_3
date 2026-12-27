<?php

// Test-only worker. Refuse any database other than the explicitly isolated test instance.
use App\Commercial\CommercialFailure;
use App\Commercial\WorkspaceCommercialService;
use App\Http\Controllers\TenantController;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = config('database.connections.mysql');
if (!app()->environment('testing') || (string) env('PRESTO_ISOLATED_MARIADB') !== '1'
    || config('database.default') !== 'mysql' || ($connection['host'] ?? null) !== '127.0.0.1'
    || ($connection['database'] ?? null) !== 'presto_phase1_audit_test'
    || !empty($connection['url']) || !empty($connection['unix_socket'])) exit(2);

try {
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if ($input['clock'] ?? null) \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($input['clock']));
    $tenant = Tenant::findOrFail($input['tenant']);
    $actor = User::findOrFail($input['actor']);
    config(['caona.enabled' => true]);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    try {
        if ($input['operation'] === 'resume') {
            config(['tenancy.enabled' => true, 'commercial.enabled' => true,
                'commercial.legacy_development_writes' => false]);
            app(\App\Commercial\CommercialAccrualRecovery::class)->resume($tenant->id);
        } elseif ($input['operation'] === 'transfer') {
            app(WorkspaceCommercialService::class)->transfer($tenant, $actor, $input['target']);
        } elseif ($input['operation'] === 'attempt') {
            app(WorkspaceCommercialService::class)->attempt($tenant, $actor, $input['offer']);
        } elseif ($input['operation'] === 'revoke') {
            $request = Request::create('/', 'PATCH', ['role' => 'owner', 'status' => 'revoked'], server: ['HTTP_ACCEPT' => 'application/json']);
            $request->setUserResolver(fn () => $actor);
            app(TenantContext::class)->run($tenant->id, fn () => app(TenantController::class)->updateMember($request, $input['target']));
        } else exit(2);
        $result = 'ok';
    } catch (CommercialFailure $failure) {
        $result = $failure->reason;
    }
    fwrite(STDOUT, json_encode(['result' => $result], JSON_THROW_ON_ERROR)."\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Synthetic worker failed: '.$error::class."\n");
    exit(1);
}
