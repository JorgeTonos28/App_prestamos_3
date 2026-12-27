<?php

// Test-only worker. Never connect unless the explicitly isolated MariaDB settings match.
use App\Identity\CoreProfile;
use App\Identity\LocalIdentityLinker;
use App\Identity\TenantInvitations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$connection = config('database.connections.mysql');
if (!app()->environment('testing') || (string) env('PRESTO_ISOLATED_MARIADB') !== '1'
    || config('database.default') !== 'mysql' || ($connection['host'] ?? null) !== '127.0.0.1'
    || ($connection['database'] ?? null) !== 'presto_phase1_audit_test'
    || !empty($connection['url']) || !empty($connection['unix_socket'])) exit(2);

// This isolated identity fixture has no commercial account.
config(['commercial.legacy_development_writes' => true]);

try {
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $profile = new CoreProfile($input['subject'], 'Synthetic', $input['email'], $input['account']);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    if ($input['operation'] === 'link') {
        $result = app(LocalIdentityLinker::class)->link($profile, $input['local_email'], 'synthetic-password')?->id;
    } elseif ($input['operation'] === 'invite') {
        $result = app(TenantInvitations::class)->respond($input['token'], $profile, $input['user_id'], true);
    } elseif ($input['operation'] === 'revoke') {
        $result = app(TenantInvitations::class)->revoke($input['tenant_id'], $input['actor_id'], $input['invitation_id']);
    } else {
        exit(2);
    }
    fwrite(STDOUT, json_encode(['result' => $result], JSON_THROW_ON_ERROR)."\n");
} catch (Throwable $error) {
    // Do not print arguments, SQL, credentials or exception messages.
    fwrite(STDERR, 'Synthetic worker failed: '.$error::class."\n");
    exit(1);
}
