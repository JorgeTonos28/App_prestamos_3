<?php

// The built-in server binds to 127.0.0.1 only. Never log payloads or headers.
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['REQUEST_URI'] ?? '') !== '/presto-webhook') {
        http_response_code(404);
        return;
    }
    [$app] = require __DIR__.'/core-stripe-webhook-bootstrap.php';
    $payload = file_get_contents('php://input');
    $signature = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    $event = Stripe\Webhook::constructEvent($payload, $signature, config('billing.stripe.webhook_secret'));
    $customer = $event->data->object->customer ?? null;
    if ($event->livemode !== false || ! is_string($customer) || $customer !== getenv('PRESTO_WEBHOOK_CUSTOMER')) {
        http_response_code(204);
        return;
    }
    $request = Illuminate\Http\Request::create('/presto-webhook', 'POST', [], [], [], [
        'HTTP_STRIPE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json',
    ], $payload);
    $app->instance('request', $request);
    $response = app(App\Http\Controllers\Webhooks\StripeWebhookController::class)(
        $request, app(App\Services\Billing\BillingConfiguration::class),
        app(App\Actions\Audit\RecordAuditEvent::class), 'sandbox',
    );
    http_response_code($response->getStatusCode());
} catch (Throwable) {
    http_response_code(400);
}
