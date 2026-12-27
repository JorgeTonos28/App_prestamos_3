<?php
// A loopback-only PHP server is placed behind the smoke runner's local TLS proxy.
$root = getenv('SMOKE_ROOT');
$dir = getenv('SMOKE_DIR');
$kind = getenv('SMOKE_KIND');
if (getenv('APP_ENV') !== 'local' || !$root || !$dir || !in_array($kind, ['core', 'presto'], true)) {
    http_response_code(503);
    exit;
}
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_SCHEME'] = 'https';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->addAbsoluteCachePathPrefix(substr($dir, 0, 2));
$app->useEnvironmentPath($dir.'/empty-env');
$app->useStoragePath($dir.'/'.$kind.'/storage');
$app->booted(function () use ($app, $dir) {
    $app->make(Illuminate\Foundation\Vite::class)->useHotFile($dir.'/vite-hot');
});
$app->make(Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (Throwable $error) use ($dir, $kind) {
    // Record only class and source location, never messages, URLs or request data.
    file_put_contents($dir.'/'.$kind.'-failure.txt', get_class($error).':'.basename($error->getFile()).':'.$error->getLine());
    return false;
});
$app->handleRequest(Illuminate\Http\Request::capture());
