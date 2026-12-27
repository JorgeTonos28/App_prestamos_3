<?php

namespace App\Tenancy;

class LocalProvisioning
{
    public static function allowed(): bool
    {
        return !config('caona.enabled') && app()->environment(['local', 'testing']) && (bool) config('tenancy.local_provisioning');
    }
}