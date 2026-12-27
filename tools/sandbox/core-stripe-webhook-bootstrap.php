<?php

// Shared exclusively by the loopback-only synthetic webhook smoke test.
$root = getenv('PRESTO_CORE_PATH') ?: '';
$runDir = getenv('PRESTO_WEBHOOK_RUN_DIR') ?: '';
if (getenv('APP_ENV') !== 'local' || getenv('BILLING_ENVIRONMENT') !== 'sandbox'
    || getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== $runDir.'/test.sqlite'
    || ! is_file($runDir.'/test.sqlite') || ! is_file($root.'/artisan') || is_file($runDir.'/.env')
    || ! preg_match('/^rk_test_[A-Za-z0-9]+$/D', (string) getenv('STRIPE_SANDBOX_SECRET_KEY'))) {
    throw new RuntimeException('Invalid isolated environment.');
}
require_once $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->addAbsoluteCachePathPrefix(substr($runDir, 0, 2));
$app->useEnvironmentPath($runDir);
$app->useStoragePath($runDir.'/storage');
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
config([
    'app_launch.environment' => 'development',
    'caona.urls.admin' => 'https://core.example.test',
    'billing.sandbox.enabled' => true, 'billing.sandbox.environment' => 'sandbox',
    'billing.sandbox.apps' => ['presto'],
    'billing.sandbox.urls' => ['success' => 'https://core.example.test/billing/success',
        'cancel' => 'https://core.example.test/billing/cancel', 'portal_return' => 'https://core.example.test/billing'],
    'queue.default' => 'sync',
]);
if (! $app->environment('local') || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== $runDir.'/test.sqlite') {
    throw new RuntimeException('Invalid isolated database.');
}
return [$app, $kernel];
