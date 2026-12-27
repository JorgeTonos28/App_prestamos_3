<?php

return [
    'enabled' => env('PRESTO_COMMERCIAL_ENABLED', false),
    'environment' => 'sandbox',
    'app' => 'presto',
    // Deployment-controlled configuration. Invalid values fail closed.
    'archive_days' => env('PRESTO_ARCHIVE_DAYS', 90),
    'proof_key' => env('PRESTO_WORKSPACE_PROOF_KEY'),
    'status_key' => env('PRESTO_WORKSPACE_STATUS_KEY'),
    // Legacy test fixtures predate commercial enforcement. Never honored in production.
    'legacy_development_writes' => env('PRESTO_LEGACY_DEVELOPMENT_WRITES', false),
    'stripe_hosts' => ['checkout' => 'checkout.stripe.com', 'portal' => 'billing.stripe.com'],
];
