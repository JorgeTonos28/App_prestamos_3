<?php

return [
    'enabled' => env('PRESTO_CAONA_ENABLED', false),
    'google_enabled' => env('PRESTO_CAONA_GOOGLE_ENABLED', false),
    'origin' => env('PRESTO_CAONA_ORIGIN'),
    'callback' => env('PRESTO_CAONA_CALLBACK'),
    'client_id' => env('PRESTO_CAONA_CLIENT_ID'),
    'client_secret' => env('PRESTO_CAONA_CLIENT_SECRET'),
    'flow_ttl' => 300,
    'invitation_ttl_hours' => 48,
];