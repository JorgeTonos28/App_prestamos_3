<?php

// Invoked only by presto-oauth-smoke.py with newly created temporary directories.
try {
$dir = getenv('SMOKE_DIR');
if (!$dir || !is_file($dir.'/openssl.cnf') || getenv('APP_ENV') !== 'local') exit(2);
$mode = $argv[1] ?? '';
if ($mode === 'crypto') {
    $options = ['private_key_bits' => 2048, 'config' => $dir.'/openssl.cnf'];
    $tls = openssl_pkey_new($options);
    $csr = openssl_csr_new(['commonName' => 'localhost'], $tls, $options);
    $cert = openssl_csr_sign($csr, null, $tls, 1, $options + ['x509_extensions' => 'v3_req']);
    openssl_pkey_export($tls, $tlsPrivate, null, $options);
    openssl_x509_export($cert, $tlsPublic);
    file_put_contents($dir.'/tls.key', $tlsPrivate);
    file_put_contents($dir.'/tls.crt', $tlsPublic);
    $passport = openssl_pkey_new($options);
    openssl_pkey_export($passport, $private, null, $options);
    file_put_contents($dir.'/core/storage/oauth-private.key', $private);
    file_put_contents($dir.'/core/storage/oauth-public.key', openssl_pkey_get_details($passport)['key']);
    exit(0);
}
$root = getenv('SMOKE_ROOT');
$kind = getenv('SMOKE_KIND');
if (!in_array($kind, ['core', 'presto'], true) || !$root || !is_file($root.'/artisan')) exit(2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->addAbsoluteCachePathPrefix(substr($dir, 0, 2));
$app->useEnvironmentPath($dir.'/empty-env');
$app->useStoragePath($dir.'/'.$kind.'/storage');
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
if (!$app->environment('local') || config('database.default') !== 'sqlite'
    || realpath(dirname(config('database.connections.sqlite.database'))) !== realpath($dir)
    || basename(config('database.connections.sqlite.database')) !== $kind.'.sqlite'
    || !empty(config('database.connections.sqlite.url'))) exit(2);
if ($mode === 'migrate') {
    exit($kernel->call('migrate', ['--force' => true]) === 0 ? 0 : 1);
}
if ($mode !== 'seed' || $kind !== 'core' || !getenv('SMOKE_OAUTH_SECRET')
    || !getenv('SMOKE_PASSWORD') || !getenv('SMOKE_CALLBACK')) exit(2);

try {
$appRecord = App\Models\CoreApp::factory()->create(['slug' => 'presto',
    'status' => App\Enums\CoreAppStatus::Active, 'environments' => ['development']]);
$user = App\Models\User::factory()->create(['name' => 'Presto Synthetic',
    'email' => 'presto-oauth@example.test', 'legacy_auth_enabled' => false]);
App\Models\Account::factory()->for($user)->create();
$credential = $user->identityCredential()->make();
$credential->password_hash = getenv('SMOKE_PASSWORD');
$credential->password_changed_at = now();
$credential->save();
$scopes = ['billing:portal', 'billing:read', 'billing:write', 'read:me'];
$client = App\Models\Identity\PassportClient::query()->forceCreate([
    'name' => 'Presto local smoke', 'secret' => getenv('SMOKE_OAUTH_SECRET'), 'provider' => 'users',
    'redirect_uris' => [getenv('SMOKE_CALLBACK')], 'grant_types' => ['authorization_code'],
    'scopes' => $scopes, 'revoked' => false,
]);
$appRecord->oauthClients()->create(['environment' => 'development', 'provider' => 'passport',
    'client_id' => $client->id, 'redirect_uris' => [getenv('SMOKE_CALLBACK')],
    'scopes' => $scopes, 'status' => App\Enums\OAuthClientStatus::Active]);
echo json_encode(['client_id' => $client->id], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    $detail = 'other';
    if ($error instanceof Illuminate\Database\QueryException) {
        $message = $error->getPrevious()?->getMessage() ?? '';
        foreach (['no such table' => 'missing_table', 'no such column' => 'missing_column',
            'UNIQUE constraint' => 'unique', 'NOT NULL constraint' => 'not_null',
            'FOREIGN KEY constraint' => 'foreign_key'] as $pattern => $category) {
            if (str_contains($message, $pattern)) { $detail = $category; break; }
        }
    }
    fwrite(STDERR, 'fixture-error:'.get_class($error).':'.$error->getLine().':'.basename($error->getFile()).':'.$detail);
    exit(3);
}
} catch (Throwable $error) {
    fwrite(STDERR, 'fixture-error:'.get_class($error).':'.$error->getLine().':'.basename($error->getFile()));
    exit(3);
}
