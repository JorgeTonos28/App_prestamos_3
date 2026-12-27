<?php

// Reconcile only resources identified by a previous synthetic run.
$root = $argv[1] ?? '';
$private = $argv[2] ?? '';
if (getenv('APP_ENV') !== 'local' || getenv('BILLING_ENVIRONMENT') !== 'sandbox'
    || basename($private) !== 'presto-phase4-sandbox' || ! is_dir($private)
    || ! is_file($root.'/artisan')
    || ! preg_match('/^rk_test_[A-Za-z0-9]+$/D', (string) getenv('STRIPE_SANDBOX_SECRET_KEY'))) exit(2);

try {
    require $root.'/vendor/autoload.php';
    $stripe = new Stripe\StripeClient(getenv('STRIPE_SANDBOX_SECRET_KEY'));
    $files = glob($private.'/presto-stripe-recovery-*.json') ?: [];
    foreach ($files as $file) {
        if (is_link($file) || ! preg_match('/^presto-stripe-recovery-([a-f0-9]{24})\.json$/D', basename($file), $match)) {
            throw new RuntimeException('Invalid recovery file.');
        }
        $record = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $run = $match[1];
        if (($record['run'] ?? null) !== $run) throw new RuntimeException('Invalid recovery record.');
        $validId = static fn ($id, $prefix) => is_string($id) && preg_match('/^'.preg_quote($prefix, '/').'[A-Za-z0-9_]+$/D', $id);
        $gone = static fn ($error) => $error instanceof Stripe\Exception\InvalidRequestException && $error->getHttpStatus() === 404;
        $clock = $record['clock'] ?? null;
        if ($clock !== null) {
            if (! $validId($clock, 'clock_')) throw new RuntimeException('Invalid clock.');
            try {
                $remote = $stripe->testHelpers->testClocks->retrieve($clock, []);
                if ($remote->livemode !== false || $remote->name !== 'Presto phase4 '.$run) throw new RuntimeException('Unverified clock.');
                $stripe->testHelpers->testClocks->delete($clock, []);
            } catch (Throwable $error) { if (! $gone($error)) throw $error; }
        }
        foreach (array_merge($record['subscriptions'] ?? [], $record['hosted_subscriptions'] ?? []) as $id) {
            if (! $validId($id, 'sub_')) throw new RuntimeException('Invalid subscription.');
            try {
                $remote = $stripe->subscriptions->retrieve($id, []);
                if ($remote->status !== 'canceled') {
                    $customer = $stripe->customers->retrieve((string) $remote->customer, []);
                    if ($remote->livemode !== false || ($customer->metadata->caona_test ?? null) !== 'presto_phase4'
                        || ($customer->metadata->test_run ?? null) !== $run) throw new RuntimeException('Unverified subscription.');
                    $stripe->subscriptions->cancel($id, []);
                }
            } catch (Throwable $error) { if (! $gone($error)) throw $error; }
        }
        foreach ($record['checkout_sessions'] ?? [] as $id) {
            if (! $validId($id, 'cs_test_')) throw new RuntimeException('Invalid checkout.');
            $remote = $stripe->checkout->sessions->retrieve($id, []);
            if ($remote->status === 'open') {
                $customer = $stripe->customers->retrieve((string) $remote->customer, []);
                if ($remote->livemode !== false || ($customer->metadata->caona_test ?? null) !== 'presto_phase4'
                    || ($customer->metadata->test_run ?? null) !== $run) throw new RuntimeException('Unverified checkout.');
                $stripe->checkout->sessions->expire($id, []);
            }
        }
        foreach ($record['customers'] ?? [] as $id) {
            if (! $validId($id, 'cus_')) throw new RuntimeException('Invalid customer.');
            $remote = $stripe->customers->retrieve($id, []);
            if (! ($remote->deleted ?? false)) {
                if ($remote->livemode !== false || ($remote->metadata->caona_test ?? null) !== 'presto_phase4'
                    || ($remote->metadata->test_run ?? null) !== $run) throw new RuntimeException('Unverified customer.');
                $stripe->customers->delete($id, []);
            }
        }
        unlink($file);
    }
    echo 'reconcile:ok'.PHP_EOL;
} catch (Throwable) {
    echo 'reconcile:failed'.PHP_EOL;
    exit(1);
}
