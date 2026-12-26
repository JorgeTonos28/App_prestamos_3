<?php
namespace App\Tenancy;

trait RequiresTenant
{
    protected function hasRequiredTenant(): bool
    {
        if (!config('tenancy.enabled') || app(TenantContext::class)->id() !== null) return true;
        $this->error('A validated tenant context is required. Use tenants:run for scheduled tasks.');
        return false;
    }
}
