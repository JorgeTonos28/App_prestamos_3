<?php

return [
    'enabled' => env('PRESTO_COMMERCIAL_ENABLED', false),
    'environment' => 'sandbox',
    'app' => 'presto',
    'proof_key' => env('PRESTO_WORKSPACE_PROOF_KEY'),
    'stripe_hosts' => ['checkout' => 'checkout.stripe.com', 'portal' => 'billing.stripe.com'],
];
