<?php

// Runs only in the child process created by Invoke-PrestoCoreSandbox.ps1.
// Use an empty environment directory and an in-memory database.
$root = $argv[1] ?? '';
$private = $argv[2] ?? '';
if (getenv('APP_ENV') !== 'local' || getenv('CAONA_APP_ENVIRONMENT') !== 'development'
    || getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== ':memory:'
    || !is_file($root.'/artisan') || !is_dir($private) || is_file($private.'/.env')) exit(2);

try {
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->addAbsoluteCachePathPrefix(substr($private, 0, 2));
    $app->useEnvironmentPath($private);
    $app->useStoragePath($private.'/runtime');
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    if (!$app->environment('local') || config('database.default') !== 'sqlite'
        || config('database.connections.sqlite.database') !== ':memory:'
        || config('billing.sandbox.environment') !== 'sandbox') exit(2);
    exit($kernel->call('presto:catalog-sync') === 0 ? 0 : 1);
} catch (Throwable) {
    exit(1);
}
