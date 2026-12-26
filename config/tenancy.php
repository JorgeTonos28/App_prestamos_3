<?php

return [
    'local_provisioning' => env('PRESTO_LOCAL_PROVISIONING', false),
    'enabled' => env('APP_ENV') === 'testing' ? env('TENANCY_ENABLED', true) : true,
];
