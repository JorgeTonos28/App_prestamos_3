<?php

// Invoked only by Invoke-PrestoCoreSandbox.ps1. No provider payloads or URLs are printed.
$root = $argv[1] ?? '';
$private = $argv[2] ?? '';
if (getenv('APP_ENV') !== 'local' || getenv('CAONA_APP_ENVIRONMENT') !== 'development'
    || getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== ':memory:'
    || getenv('BILLING_ENVIRONMENT') !== 'sandbox' || ! is_file($root.'/artisan')
    || ! is_dir($private) || is_file($private.'/.env')
    || ! preg_match('/^(?:sk|rk)_test_[A-Za-z0-9]+$/D', (string) getenv('STRIPE_SANDBOX_SECRET_KEY'))) {
    exit(2);
}

$stage = 'bootstrap';
$stripe = null;
$clockId = null;
$customerIds = [];
$checkoutIds = [];
$subscriptionIds = [];
$hostedSubscriptionIds = [];
$failed = false;
$run = bin2hex(random_bytes(12));
function reportStage(string $stage, string $result = 'ok'): void
{
    echo $stage.':'.$result.PHP_EOL;
}
function ensure(bool $condition): void
{
    if (! $condition) {
        throw new RuntimeException('Synthetic validation failed.');
    }
}

function completeHostedCheckout(string $url): int
{
    ensure(str_starts_with($url, 'https://checkout.stripe.com/'));
    $environment = [];
    foreach (['SystemRoot', 'PATH', 'TEMP', 'TMP', 'USERPROFILE', 'PRESTO_PLAYWRIGHT_MODULE', 'PRESTO_BROWSER_EXE'] as $key) {
        $value = getenv($key);
        if ($value !== false) $environment[$key] = $value;
    }
    // The browser never receives the Stripe API key. The hosted URL travels through stdin.
    $process = proc_open(['node', __DIR__.'/hosted-checkout.cjs'], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, null, $environment, ['bypass_shell' => true]);
    ensure(is_resource($process));
    fwrite($pipes[0], json_encode(['url' => $url], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return proc_close($process);
}

try {
    putenv('APP_KEY=base64:'.base64_encode(random_bytes(32)));
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->addAbsoluteCachePathPrefix(substr($private, 0, 2));
    $app->useEnvironmentPath($private);
    $app->useStoragePath($private.'/runtime');
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    ensure($app->environment('local') && config('database.default') === 'sqlite'
        && config('database.connections.sqlite.database') === ':memory:'
        && config('billing.sandbox.environment') === 'sandbox');

    // The tax choice below is confined to this synthetic test, never a launch decision.
    config([
        'app_launch.environment' => 'development',
        'caona.urls.admin' => 'https://core.example.test',
        'caona.identity.internal.enabled' => true,
        'caona.identity.internal.oauth_enabled' => true,
        'caona.identity.internal.oauth_environment' => 'development',
        'workspace_commercial.apps.presto.enabled' => true,
        'workspace_commercial.apps.presto.tax_mode' => 'none',
        'billing.sandbox.enabled' => true,
        'billing.sandbox.purchases_enabled' => true,
        'billing.sandbox.apps' => ['presto'],
        'billing.sandbox.urls' => ['success' => 'https://core.example.test/billing/success',
            'cancel' => 'https://core.example.test/billing/cancel', 'portal_return' => 'https://core.example.test/billing'],
        'billing.return_urls.sandbox.presto' => 'https://presto.example.test/membership',
        'billing.stripe.webhook_secret' => 'whsec_'.bin2hex(random_bytes(24)),
        'queue.default' => 'sync',
    ]);
    $stage = 'migration';
    ensure($kernel->call('migrate', ['--force' => true]) === 0);
    reportStage($stage);
    $stage = 'catalog';
    ensure($kernel->call('presto:catalog-sync') === 0);
    reportStage($stage);
    // Publish only to the isolated in-memory SQLite database.
    $stage = 'catalog_publish';
    ensure($kernel->call('presto:catalog-sync', ['--apply' => true]) === 0);
    reportStage($stage);
    $stripe = new Stripe\StripeClient(['api_key' => getenv('STRIPE_SANDBOX_SECRET_KEY'),
        'stripe_version' => config('billing.stripe.api_version')]);

    $stage = 'workspace';
    $coreApp = App\Models\CoreApp::query()->where('slug', 'presto')->firstOrFail();
    $owner = App\Models\User::factory()->oidc()->create();
    $scopes = ['read:me', 'billing:read', 'billing:write', 'billing:portal'];
    $registry = App\Models\OAuthClient::factory()->for($coreApp, 'app')->create([
        'client_id' => (string) Illuminate\Support\Str::uuid(), 'environment' => 'development',
        'provider' => 'passport', 'status' => 'active', 'scopes' => $scopes,
    ]);
    App\Models\Identity\PassportClient::query()->forceCreate([
        'id' => $registry->client_id, 'name' => 'Synthetic Presto',
        'secret' => bin2hex(random_bytes(32)), 'redirect_uris' => $registry->redirect_uris,
        'grant_types' => ['authorization_code'], 'scopes' => $scopes, 'revoked' => false,
    ]);
    $token = App\Models\Identity\PassportAccessToken::query()->forceCreate([
        'id' => Illuminate\Support\Str::random(80), 'user_id' => $owner->id,
        'client_id' => $registry->client_id, 'scopes' => $scopes, 'revoked' => false,
        'expires_at' => now()->addMinutes(15),
    ]);
    $workspace = app(App\Services\Commercial\WorkspaceAccounts::class)
        ->bind($coreApp, (string) Illuminate\Support\Str::ulid(), 'sandbox', $owner, 1);
    $price = App\Models\BillingPrice::query()->where('external_price_id', getenv('PRESTO_SANDBOX_MONTHLY_PRICE_ID'))->firstOrFail();
    $request = Illuminate\Http\Request::create('https://core.example.test/', 'POST', ['offer_id' => $price->public_id]);
    $route = new Illuminate\Routing\Route('POST', '/', fn () => null);
    $route->bind($request);
    $route->setParameter('app', $coreApp);
    $request->setRouteResolver(fn () => $route);
    $request->attributes->set(App\Services\Identity\InternalBearerTokens::ATTRIBUTE, $token);
    $app->instance('request', $request);
    $request->setUserResolver(fn () => $owner);
    $commercial = app(App\Services\Commercial\WorkspaceCommercial::class);
    reportStage($stage);

    $stage = 'checkout';
    $key = (string) Illuminate\Support\Str::uuid();
    $request->headers->set('Idempotency-Key', $key);
    $checkout = $commercial->execute($request, $workspace, $owner, 'checkout');
    ensure(is_string($checkout['url'] ?? null) && str_starts_with($checkout['url'], 'https://checkout.stripe.com/'));
    $operation = App\Models\BillingOperation::query()->where('public_id', $checkout['operation_id'])->firstOrFail();
    $checkoutIds[] = $operation->provider_id;
    $customer = App\Models\BillingCustomer::query()->where('account_id', $workspace->account_id)->firstOrFail();
    $customerIds[] = $customer->external_customer_id;
    $tagged = $stripe->customers->update($customer->external_customer_id, [
        'metadata' => ['caona_test' => 'presto_phase4', 'test_run' => $run],
    ]);
    ensure($tagged->livemode === false);
    reportStage($stage);
    $stage = 'checkout_retry';
    $retry = $commercial->execute($request, $workspace, $owner, 'checkout');
    ensure($retry['operation_id'] === $checkout['operation_id'] && $retry['url'] === $checkout['url']);
    reportStage($stage);

    if (getenv('PRESTO_HOSTED_CHECKOUT') === '1') {
        $stage = 'hosted_checkout';
        $browserResult = completeHostedCheckout($checkout['url']);
        // Browser accessibility alerts may be informational. Stripe's Test session is authoritative.
        $stage = 'hosted_confirm';
        $session = null;
        for ($attempt = 0; $attempt < 15; $attempt++) {
            $session = $stripe->checkout->sessions->retrieve($operation->provider_id, []);
            if ($session->status === 'complete') break;
            sleep(2);
        }
        if ($session->status !== 'complete') {
            if ($browserResult >= 10 && $browserResult <= 29) reportStage('hosted_'.$browserResult, 'failed');
            $stage = $session->status === 'expired' ? 'hosted_expired' : 'hosted_open';
        } elseif ($session->payment_status !== 'paid') {
            $stage = 'hosted_unpaid';
        }
        ensure($session->livemode === false && $session->status === 'complete' && $session->payment_status === 'paid');
        $hostedSubscriptionIds[] = is_string($session->subscription) ? $session->subscription : $session->subscription->id;
        $stage = 'hosted_observe';
        $observed = $commercial->execute($request, $workspace, $owner, 'checkout-status');
        ensure($observed['state'] === 'completed');
        $stage = 'hosted_sync';
        app(App\Services\Billing\StripeSubscriptionSynchronizer::class)->sync($hostedSubscriptionIds[0], now()->toImmutable());
        $stage = 'hosted_status';
        ensure($commercial->serviceStatus($workspace->fresh(), $coreApp)['state'] === 'active');
        reportStage('hosted_confirm');
    }

    // Closing the unused hosted session permits a separate synthetic subscription test.
    if (getenv('PRESTO_HOSTED_CHECKOUT') !== '1') {
        $expired = $stripe->checkout->sessions->expire($operation->provider_id, []);
        ensure($expired->livemode === false && $expired->status === 'expired');
    }

    // Portal requires an existing Stripe customer and uses the dedicated configuration.
    $stage = 'portal';
    $request->headers->set('Idempotency-Key', (string) Illuminate\Support\Str::uuid());
    $portal = $commercial->execute($request, $workspace, $owner, 'portal');
    ensure(is_string($portal['url'] ?? null) && str_starts_with($portal['url'], 'https://billing.stripe.com/'));
    reportStage($stage);

    $stage = 'clock';
    $clock = $stripe->testHelpers->testClocks->create(['frozen_time' => time(),
        'name' => 'Presto phase4 '.$run]);
    ensure($clock->livemode === false);
    $clockId = $clock->id;
    reportStage($stage);

    $stage = 'subscription';
    $second = app(App\Services\Commercial\WorkspaceAccounts::class)
        ->bind($coreApp, (string) Illuminate\Support\Str::ulid(), 'sandbox', $owner, 1);
    $remoteCustomer = $stripe->customers->create(['test_clock' => $clockId,
        'metadata' => ['caona_account_id' => $second->account->public_id, 'caona_test' => 'presto_phase4', 'test_run' => $run]]);
    ensure($remoteCustomer->livemode === false);
    $customerIds[] = $remoteCustomer->id;
    App\Models\BillingCustomer::query()->create(['account_id' => $second->account_id,
        'provider' => 'stripe', 'environment' => 'sandbox', 'external_customer_id' => $remoteCustomer->id]);
    $method = $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $remoteCustomer->id]);
    ensure($method->livemode === false);
    $stage = 'manual_coverage';
    $operator = App\Models\User::factory()->oidc()->admin()->create();
    $coverageEnd = now()->addDays(3)->startOfSecond();
    ensure($kernel->call('workspace:record-coverage', [
        'workspace' => $second->public_id, 'actor' => $operator->caona_user_id,
        'ends' => $coverageEnd->utc()->format('Y-m-d\TH:i:s\Z'), 'reference' => 'TEST-'.$run,
        'reason' => 'Synthetic external payment', '--apply' => true,
    ]) === 0);
    ensure($commercial->serviceStatus($second->fresh(), $coreApp)['state'] === 'manual');
    reportStage($stage);
    $stage = 'manual_checkout';
    $request->headers->set('Idempotency-Key', (string) Illuminate\Support\Str::uuid());
    $deferred = $commercial->execute($request, $second->fresh(), $owner, 'checkout');
    $deferredOp = App\Models\BillingOperation::query()->where('public_id', $deferred['operation_id'])->firstOrFail();
    $checkoutIds[] = $deferredOp->provider_id;
    ensure(($deferredOp->request_data['deferred_until'] ?? null) === $coverageEnd->timestamp);
    $stripe->checkout->sessions->expire($deferredOp->provider_id, []);
    reportStage($stage);
    $stage = 'subscription';
    $sub = $stripe->subscriptions->create(['customer' => $remoteCustomer->id,
        'items' => [['price' => $price->external_price_id]], 'default_payment_method' => $method->id,
        'trial_end' => $coverageEnd->timestamp,
        'metadata' => ['caona_account_id' => $second->account->public_id]]);
    ensure($sub->livemode === false && $sub->status === 'trialing');
    $subscriptionIds[] = $sub->id;
    reportStage($stage);

    $stage = 'event_lookup';
    // Replay a real Stripe event with a locally generated signing secret.
    $event = null;
    for ($attempt = 0; $attempt < 10 && $event === null; $attempt++) {
        $events = $stripe->events->all(['type' => 'customer.subscription.created', 'limit' => 100,
            'created' => ['gte' => $clock->frozen_time - 60]]);
        foreach ($events->autoPagingIterator() as $candidate) {
            if ($candidate->data->object->id === $sub->id && $candidate->livemode === false) {
                $event = $candidate;
                break;
            }
        }
        if ($event === null) sleep(2);
    }
    ensure($event !== null);
    $stage = 'event_handler';
    $payload = $event->toJSON();
    $timestamp = time();
    $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, config('billing.stripe.webhook_secret'));
    $webhook = Illuminate\Http\Request::create('/webhooks/stripe', 'POST', [], [], [], [], $payload);
    $webhook->headers->set('Stripe-Signature', $signature);
    $handler = app(App\Http\Controllers\Webhooks\StripeWebhookController::class);
    $response = $handler($webhook, app(App\Services\Billing\BillingConfiguration::class),
        app(App\Actions\Audit\RecordAuditEvent::class), 'sandbox');
    ensure($response->getStatusCode() === 200);
    $stage = 'event_projection';
    $localSub = App\Models\Subscription::query()->where('external_subscription_id', $sub->id)->firstOrFail();
    ensure($localSub->confirmed_paid_through === null);
    $stage = 'event_manual';
    ensure($commercial->serviceStatus($second->fresh(), $coreApp)['state'] === 'manual');
    reportStage('signed_event');
    $stage = 'duplicate_event';
    $duplicate = $handler($webhook, app(App\Services\Billing\BillingConfiguration::class),
        app(App\Actions\Audit\RecordAuditEvent::class), 'sandbox');
    ensure($duplicate->getStatusCode() === 200 && $duplicate->getData(true)['duplicate'] === true);
    reportStage($stage);

    $stage = 'cancellation';
    $stripe->subscriptions->update($sub->id, ['cancel_at_period_end' => true]);
    app(App\Services\Billing\StripeSubscriptionSynchronizer::class)->sync($sub->id, now()->toImmutable());
    ensure($commercial->serviceStatus($second->fresh(), $coreApp)['state'] === 'manual');
    $stripe->subscriptions->update($sub->id, ['cancel_at_period_end' => false]);
    reportStage($stage);

    $stage = 'deferred_charge';
    $stripe->testHelpers->testClocks->advance($clockId, ['frozen_time' => $coverageEnd->timestamp + 7200]);
    $deadline = time() + 90;
    do {
        sleep(2);
        $currentClock = $stripe->testHelpers->testClocks->retrieve($clockId, []);
    } while ($currentClock->status === 'advancing' && time() < $deadline);
    ensure($currentClock->status === 'ready');
    // Core must evaluate coverage at the same simulated instant as Stripe.
    Carbon\Carbon::setTestNow(Carbon\Carbon::createFromTimestampUTC($currentClock->frozen_time));
    Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::createFromTimestampUTC($currentClock->frozen_time));
    $stage = 'deferred_sync';
    app(App\Services\Billing\StripeSubscriptionSynchronizer::class)->sync($sub->id, now()->toImmutable());
    $stage = 'deferred_paid';
    ensure($localSub->refresh()->confirmed_paid_through !== null);
    $stage = 'deferred_status';
    ensure($commercial->serviceStatus($second->fresh(), $coreApp)['state'] === 'active');
    reportStage('deferred_charge');

    $stage = 'renewal';
    $initialEnd = $localSub->confirmed_paid_through->timestamp;
    $stripe->testHelpers->testClocks->advance($clockId, ['frozen_time' => $initialEnd + 7200]);
    $deadline = time() + 90;
    do {
        sleep(2);
        $currentClock = $stripe->testHelpers->testClocks->retrieve($clockId, []);
    } while ($currentClock->status === 'advancing' && time() < $deadline);
    ensure($currentClock->status === 'ready');
    Carbon\Carbon::setTestNow(Carbon\Carbon::createFromTimestampUTC($currentClock->frozen_time));
    Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::createFromTimestampUTC($currentClock->frozen_time));
    app(App\Services\Billing\StripeSubscriptionSynchronizer::class)->sync($sub->id, now()->toImmutable());
    ensure($localSub->refresh()->confirmed_paid_through->timestamp > $initialEnd);
    reportStage($stage);

    $stage = 'failed_payment';
    $bad = $stripe->paymentMethods->attach('pm_card_chargeCustomerFail', ['customer' => $remoteCustomer->id]);
    ensure($bad->livemode === false);
    $stripe->subscriptions->update($sub->id, ['default_payment_method' => $bad->id]);
    $nextEnd = $localSub->confirmed_paid_through->timestamp;
    $stripe->testHelpers->testClocks->advance($clockId, ['frozen_time' => $nextEnd + 7200]);
    $deadline = time() + 90;
    do {
        sleep(2);
        $currentClock = $stripe->testHelpers->testClocks->retrieve($clockId, []);
    } while ($currentClock->status === 'advancing' && time() < $deadline);
    ensure($currentClock->status === 'ready');
    Carbon\Carbon::setTestNow(Carbon\Carbon::createFromTimestampUTC($currentClock->frozen_time));
    Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::createFromTimestampUTC($currentClock->frozen_time));
    $failedSub = $stripe->subscriptions->retrieve($sub->id, []);
    ensure(in_array($failedSub->status, ['past_due', 'unpaid'], true));
    app(App\Services\Billing\StripeSubscriptionSynchronizer::class)->sync($sub->id, now()->toImmutable());
    ensure($localSub->refresh()->status === App\Enums\SubscriptionStatus::PastDue
        || $localSub->status === App\Enums\SubscriptionStatus::Unpaid);
    reportStage($stage);

    $stage = 'failed_renewal_event_lookup';
    // Use a real Test invoice event and the normal signed webhook path.
    $failureEvent = null;
    for ($attempt = 0; $attempt < 10 && $failureEvent === null; $attempt++) {
        $events = $stripe->events->all(['type' => 'invoice.payment_failed', 'limit' => 100,
            'created' => ['gte' => $clock->frozen_time - 60]]);
        foreach ($events->autoPagingIterator() as $candidate) {
            $invoice = $candidate->data->object->toArray();
            $subscription = data_get($invoice, 'parent.subscription_details.subscription') ?? ($invoice['subscription'] ?? null);
            if (is_array($subscription)) $subscription = $subscription['id'] ?? null;
            if ($candidate->livemode === false && $subscription === $sub->id
                && ($invoice['billing_reason'] ?? null) === 'subscription_cycle') {
                $failureEvent = $candidate;
                break;
            }
        }
        if ($failureEvent === null) sleep(2);
    }
    ensure($failureEvent !== null);
    $stage = 'failed_renewal_signature';
    $payload = $failureEvent->toJSON();
    $timestamp = time();
    $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, config('billing.stripe.webhook_secret'));
    $webhook = Illuminate\Http\Request::create('/webhooks/stripe', 'POST', [], [], [], [], $payload);
    $webhook->headers->set('Stripe-Signature', $signature);
    $response = app(App\Http\Controllers\Webhooks\StripeWebhookController::class)($webhook,
        app(App\Services\Billing\BillingConfiguration::class), app(App\Actions\Audit\RecordAuditEvent::class), 'sandbox');
    ensure($response->getStatusCode() === 200);
    $stage = 'failed_renewal_policy';
    $policy = $commercial->serviceStatus($second->fresh(), $coreApp)['operational_policy'];
    if ($policy['state'] !== 'grace') {
        $state = in_array($policy['state'], ['pending','unknown','suspended','active','blocked','none'], true) ? $policy['state'] : 'other';
        reportStage('failed_renewal_policy_'.$state, 'failed');
        $evidence = App\Models\BillingEvent::where('external_event_id', $failureEvent->id)->first();
        $checks = [
            'exists' => $evidence !== null,
            'processed' => $evidence?->status === App\Enums\BillingEventStatus::Processed,
            'subscription' => $evidence?->related_subscription_id === $sub->id,
            'period' => $evidence?->renewal_period_start?->timestamp === $nextEnd,
            'event_time' => $evidence?->event_created_at?->timestamp >= $nextEnd,
            'status' => in_array($localSub->status, [App\Enums\SubscriptionStatus::PastDue, App\Enums\SubscriptionStatus::Unpaid], true),
            'paid_through' => $localSub->confirmed_paid_through?->timestamp === $nextEnd,
            'not_canceled' => !$localSub->cancel_at_period_end && !$localSub->canceled_at && !$localSub->ended_at,
        ];
        foreach ($checks as $name => $ok) if (!$ok) reportStage('failed_renewal_check_'.$name, 'failed');
    }
    $stage = 'failed_renewal_deadline';
    ensure($policy['state'] === 'grace' && Carbon\CarbonImmutable::parse($policy['suspension_at'])->timestamp === $nextEnd + 72 * 3600);
    reportStage('failed_renewal_grace');

    $stage = 'reactivation';
    $stripe->subscriptions->update($sub->id, ['default_payment_method' => $method->id]);
    $failedInvoice = $failedSub->latest_invoice;
    $invoiceId = is_string($failedInvoice) ? $failedInvoice : $failedInvoice->id;
    $paidInvoice = $stripe->invoices->pay($invoiceId, ['payment_method' => $method->id]);
    ensure($paidInvoice->livemode === false && $paidInvoice->status === 'paid');
    app(App\Services\Billing\StripeSubscriptionSynchronizer::class)->sync($sub->id, now()->toImmutable());
    ensure($localSub->refresh()->status === App\Enums\SubscriptionStatus::Active);
    ensure($commercial->serviceStatus($second->fresh(), $coreApp)['operational_policy']['state'] === 'active');
    reportStage($stage);
} catch (Throwable $error) {
    reportStage($stage, 'failed');
    if ($error instanceof App\Exceptions\Billing\BillingOperationException) {
        $known = ['billing_forbidden', 'billing_unavailable', 'workspace_forbidden', 'workspace_transfer_pending',
            'offer_unavailable', 'tax_configuration_required', 'purchases_paused', 'operation_in_progress',
            'session_expired', 'reconciliation_required', 'billing_client_transition_required'];
        if (in_array($error->reason, $known, true)) {
            reportStage($stage.'_'.$error->reason, 'failed');
        }
    }
    $failed = true;
} finally {
    if ($stripe !== null) {
        $clean = true;
        $subscriptionClean = true;
        $customerClean = true;
        $clockClean = true;
        foreach ($checkoutIds as $id) {
            try {
                $session = $stripe->checkout->sessions->retrieve($id, []);
                if ($session->livemode === false && $session->status === 'open') {
                    $stripe->checkout->sessions->expire($id, []);
                }
            } catch (Throwable) { $clean = false; }
        }
        if ($clockId !== null) {
            try {
                $stripe->testHelpers->testClocks->delete($clockId, []);
            } catch (Throwable) { $clockClean = false; }
        }
        // Deleting the test clock removes its associated test objects.
        if ($clockId === null || ! $clockClean) {
            foreach ($subscriptionIds as $id) {
                try {
                    $subscription = $stripe->subscriptions->retrieve($id, []);
                    if ($subscription->livemode === false && $subscription->status !== 'canceled') {
                        $stripe->subscriptions->cancel($id, []);
                    }
                } catch (Throwable) { $subscriptionClean = false; }
            }
        }
        foreach ($customerIds as $id) {
            try {
                $customer = $stripe->customers->retrieve($id, []);
                if (($customer->livemode ?? null) === false && ! ($customer->deleted ?? false)) {
                    $stripe->customers->delete($id, []);
                }
            } catch (Throwable) { $customerClean = false; }
        }
        // Customer deletion can already have canceled a hosted subscription.
        foreach ($hostedSubscriptionIds as $id) {
            try {
                $subscription = $stripe->subscriptions->retrieve($id, []);
                if ($subscription->livemode !== false) { $subscriptionClean = false; continue; }
                if ($subscription->status !== 'canceled') $stripe->subscriptions->cancel($id, []);
            } catch (Throwable $error) {
                if (! ($error instanceof Stripe\Exception\InvalidRequestException && $error->getHttpStatus() === 404)) {
                    $subscriptionClean = false;
                }
            }
        }
        $clean = $clean && $subscriptionClean && $customerClean && $clockClean;
        if (! $clean) {
            // IDs only, kept in the ACL-protected local directory for manual reconciliation.
            file_put_contents($private.'/presto-stripe-recovery-'.$run.'.json', json_encode([
                'run' => $run, 'clock' => $clockId, 'customers' => $customerIds,
                'checkout_sessions' => $checkoutIds, 'subscriptions' => $subscriptionIds,
                'hosted_subscriptions' => $hostedSubscriptionIds,
            ], JSON_THROW_ON_ERROR), LOCK_EX);
        }
        reportStage('cleanup_subscription', $subscriptionClean ? 'ok' : 'failed');
        reportStage('cleanup_customer', $customerClean ? 'ok' : 'failed');
        reportStage('cleanup_clock', $clockClean ? 'ok' : 'failed');
        reportStage('cleanup', $clean ? 'ok' : 'failed');
        $failed = $failed || ! $clean;
    }
}
exit($failed ? 1 : 0);
