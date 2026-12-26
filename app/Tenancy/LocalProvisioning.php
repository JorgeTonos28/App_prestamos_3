<?php

namespace App\Tenancy;

class LocalProvisioning
{
    public static function allowed(): bool
    {
        return app()->environment(['local', 'testing']) && (bool) config('tenancy.local_provisioning');
    }
}