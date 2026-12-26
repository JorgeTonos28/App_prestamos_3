<?php

return [
    'enabled' => env('APP_ENV') === 'testing' ? env('TENANCY_ENABLED', true) : true,
];
