<?php

return [
    'enabled' => env('PRESTO_COMMERCIAL_ENABLED', false),
    'environment' => env('PRESTO_COMMERCIAL_ENVIRONMENT', 'sandbox'),
    'live_status_enabled' => env('PRESTO_LIVE_STATUS_ENABLED', false),
    'live_status_key' => env('PRESTO_LIVE_STATUS_KEY'),
    'live_actions_enabled' => env('PRESTO_LIVE_ACTIONS_ENABLED', false),
    'live_action_key' => env('PRESTO_LIVE_ACTION_KEY'),
    'app' => 'presto',
    // Deployment-controlled configuration. Invalid values fail closed.
    'archive_days' => env('PRESTO_ARCHIVE_DAYS', 90),
    'proof_key' => env('PRESTO_WORKSPACE_PROOF_KEY'),
    'status_key' => env('PRESTO_WORKSPACE_STATUS_KEY'),
    // Legacy test fixtures predate commercial enforcement. Never honored in production.
    'legacy_development_writes' => env('PRESTO_LEGACY_DEVELOPMENT_WRITES', false),
    'stripe_hosts' => ['checkout' => 'checkout.stripe.com', 'portal' => 'billing.stripe.com'],
];
