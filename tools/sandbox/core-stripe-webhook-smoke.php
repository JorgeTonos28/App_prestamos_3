<?php

// Real Stripe CLI forwarding to a disposable, loopback-only Core instance.
$root = $argv[1] ?? '';
$private = $argv[2] ?? '';
$cli = getenv('PRESTO_STRIPE_CLI_PATH') ?: '';
if (getenv('APP_ENV') !== 'local' || getenv('BILLING_ENVIRONMENT') !== 'sandbox'
    || basename($private) !== 'presto-phase4-sandbox' || ! is_dir($private) || ! is_file($cli)
    || ! is_file($root.'/artisan')
    || ! preg_match('/^rk_test_[A-Za-z0-9]+$/D', (string) getenv('STRIPE_SANDBOX_SECRET_KEY'))) exit(2);

$run = bin2hex(random_bytes(12));
$dir = $private.'/webhook-'.$run;
$stage = 'webhook_database';
$server = $listener = null;
$customerId = $subscriptionId = null;
$stripe = null;
$failed = false;
$null = 'NUL';
function webhookStage(string $stage, bool $ok = true): void { echo $stage.($ok ? ':ok' : ':failed').PHP_EOL; }
function webhookCheck(bool $value): void { if (! $value) throw new RuntimeException('Synthetic check failed.'); }
function webhookEnv(string $key, string $value): void {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
function webhookStop($process): void {
    if (is_resource($process)) {
        if (proc_get_status($process)['running']) proc_terminate($process);
        proc_close($process);
    }
}
function webhookRemoveRun(string $dir, string $private): void {
    $base = realpath($private);
    $target = realpath($dir);
    if (! $base || ! $target || dirname($target) !== $base || ! preg_match('/^webhook-[a-f0-9]{24}$/D', basename($target)) || is_link($dir)) {
        throw new RuntimeException('Unsafe cleanup path.');
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) {
        $path = $entry->getPathname();
        $resolved = realpath($path);
        if ($entry->isLink() || ! $resolved || ! str_starts_with($resolved, $target.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Unsafe cleanup entry.');
        }
        if ($entry->isDir()) rmdir($path); else unlink($path);
    }
    rmdir($target);
}

try {
    webhookCheck(! file_exists($dir) && mkdir($dir, 0700));
    touch($dir.'/test.sqlite');
    foreach ([
        'PRESTO_CORE_PATH' => $root, 'PRESTO_WEBHOOK_RUN_DIR' => $dir,
        'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dir.'/test.sqlite',
        'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'QUEUE_CONNECTION' => 'sync',
        'APP_CONFIG_CACHE' => $dir.'/config-cache.php', 'APP_SERVICES_CACHE' => $dir.'/services.php',
        'APP_PACKAGES_CACHE' => $dir.'/packages.php', 'LOG_CHANNEL' => 'stderr',
    ] as $key => $value) webhookEnv($key, $value);
    [$app, $kernel] = require __DIR__.'/core-stripe-webhook-bootstrap.php';
    webhookCheck($kernel->call('migrate', ['--force' => true]) === 0);
    webhookCheck($kernel->call('presto:catalog-sync', ['--apply' => true]) === 0);
    $appRecord = App\Models\CoreApp::query()->where('slug', 'presto')->firstOrFail();
    $owner = App\Models\User::factory()->oidc()->create();
    $workspace = app(App\Services\Commercial\WorkspaceAccounts::class)
        ->bind($appRecord, (string) Illuminate\Support\Str::ulid(), 'sandbox', $owner, 1);
    $customer = app(App\Services\Billing\BillingCustomerService::class)
        ->getOrCreate($workspace->account, App\Enums\BillingEnvironment::Sandbox, true);
    $customerId = $customer->external_customer_id;
    $stripe = new Stripe\StripeClient(getenv('STRIPE_SANDBOX_SECRET_KEY'));
    $remote = $stripe->customers->update($customer->external_customer_id, [
        'metadata' => ['caona_test' => 'presto_phase4', 'test_run' => $run],
    ]);
    webhookCheck($remote->livemode === false);
    $customerId = $remote->id;
    webhookStage($stage);

    $stage = 'webhook_cli';
    $cliConfig = $dir.'/stripe-cli.toml';
    $device = 'presto-phase4-'.$run;
    $cliEnv = [];
    foreach (['SystemRoot', 'PATH', 'TEMP', 'TMP'] as $key) if (($v = getenv($key)) !== false) $cliEnv[$key] = $v;
    foreach (['HOME', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'XDG_CONFIG_HOME'] as $key) $cliEnv[$key] = $dir;
    $cliEnv['STRIPE_API_KEY'] = getenv('STRIPE_SANDBOX_SECRET_KEY');
    $cliEnv['STRIPE_CLI_TELEMETRY_OPTOUT'] = '1';
    $base = [$cli, '--config', $cliConfig, '--device-name', $device, '--log-level', 'error', '--color', 'off'];
    $descriptors = [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['file', 'NUL', 'a']];
    $probe = proc_open([...$base, 'listen', '--skip-update', '--print-secret'], $descriptors, $pipes, $dir, $cliEnv, ['bypass_shell' => true]);
    webhookCheck(is_resource($probe));
    $signingSecret = trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    webhookCheck(proc_close($probe) === 0 && preg_match('/^whsec_[A-Za-z0-9]+$/D', $signingSecret));
    webhookEnv('STRIPE_SANDBOX_WEBHOOK_SECRET', $signingSecret);
    webhookEnv('PRESTO_WEBHOOK_CUSTOMER', $customerId);
    webhookStage($stage);

    $stage = 'webhook_listener';
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    webhookCheck(is_resource($socket));
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    webhookCheck(is_string($address) && preg_match('/^127\.0\.0\.1:\d+$/D', $address));
    $quiet = [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'a'], 2 => ['file', 'NUL', 'a']];
    $server = proc_open([PHP_BINARY, '-S', $address, __DIR__.'/core-stripe-webhook-router.php'],
        $quiet, $pipes, $dir, getenv(), ['bypass_shell' => true]);
    webhookCheck(is_resource($server));
    $ready = false;
    for ($i = 0; $i < 30; $i++) {
        $connection = @stream_socket_client('tcp://'.$address, $errno, $error, 0.2);
        if (is_resource($connection)) { fclose($connection); $ready = true; break; }
        usleep(200000);
    }
    webhookCheck($ready);
    $listener = proc_open([...$base, 'listen', '--skip-update', '--events-from', '@self',
        '--events', 'customer.subscription.created,customer.subscription.updated,invoice.paid,invoice.payment_failed',
        '--forward-to', 'http://'.$address.'/presto-webhook'], $quiet, $pipes, $dir, $cliEnv, ['bypass_shell' => true]);
    webhookCheck(is_resource($listener));
    sleep(8);
    webhookCheck(proc_get_status($listener)['running']);
    webhookStage($stage);

    $stage = 'webhook_created';
    $method = $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $customerId]);
    webhookCheck($method->livemode === false);
    $sub = $stripe->subscriptions->create(['customer' => $customerId,
        'items' => [['price' => getenv('PRESTO_SANDBOX_MONTHLY_PRICE_ID')]], 'default_payment_method' => $method->id,
        'metadata' => ['caona_account_id' => $workspace->account->public_id, 'caona_test' => 'presto_phase4', 'test_run' => $run]]);
    webhookCheck($sub->livemode === false);
    $subscriptionId = $sub->id;
    $waitFor = static function (string $type, bool $canceling) use ($subscriptionId): bool {
        $deadline = time() + 60;
        do {
            $event = App\Models\BillingEvent::query()->where('related_subscription_id', $subscriptionId)
                ->where('event_type', $type)->where('status', 'processed')->exists();
            $local = App\Models\Subscription::query()->where('external_subscription_id', $subscriptionId)->first();
            if ($event && $local && $local->confirmed_paid_through && (bool) $local->cancel_at_period_end === $canceling) return true;
            sleep(2);
        } while (time() < $deadline);
        return false;
    };
    webhookCheck($waitFor('customer.subscription.created', false));
    webhookStage($stage);

    $stage = 'webhook_updated';
    $stripe->subscriptions->update($subscriptionId, ['cancel_at_period_end' => true]);
    webhookCheck($waitFor('customer.subscription.updated', true));
    webhookStage($stage);
} catch (Throwable) {
    webhookStage($stage, false);
    $failed = true;
} finally {
    webhookStop($listener);
    webhookStop($server);
    if (isset($app)) {
        try { $app->make('db')->disconnect(); } catch (Throwable) {}
    }
    $clean = true;
    if ($stripe && $customerId) {
        try {
            $remote = $stripe->customers->retrieve($customerId, []);
            webhookCheck($remote->livemode === false && ($remote->metadata->caona_test ?? null) === 'presto_phase4'
                && ($remote->metadata->test_run ?? null) === $run);
            $stripe->customers->delete($customerId, []);
        } catch (Throwable) {
            $clean = false;
            file_put_contents($private.'/presto-stripe-recovery-'.$run.'.json', json_encode([
                'run' => $run, 'clock' => null, 'customers' => [$customerId],
                'checkout_sessions' => [], 'subscriptions' => $subscriptionId ? [$subscriptionId] : [],
            ], JSON_THROW_ON_ERROR), LOCK_EX);
        }
    }
    if (is_dir($dir)) {
        try { webhookRemoveRun($dir, $private); } catch (Throwable) { $clean = false; }
    }
    webhookStage('webhook_cleanup', $clean);
    $failed = $failed || ! $clean;
}
exit($failed ? 1 : 0);
