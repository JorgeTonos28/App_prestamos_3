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

    protected function canWriteCommercially(): bool
    {
        $access = app(\App\Commercial\CommercialAccess::class);
        if ($access->legacy()) return true;
        $id = app(TenantContext::class)->id();
        if (!$id) return false;
        try {
            $access->assertWritable($id);
            return true;
        } catch (\App\Commercial\CommercialWriteDenied) {
            $this->info('Tarea omitida por el estado comercial de la cartera.');
            return false;
        }
    }

    protected function canContinueFinancially(): bool
    {
        $access = app(\App\Commercial\CommercialAccess::class);
        if ($access->legacy()) return true;
        $id = app(TenantContext::class)->id();
        if (!$id) return false;
        return in_array($access->decision($id), ['active','grace','suspended'], true);
    }

    protected function runFinancialContinuity(\Closure $operation): mixed
    {
        $access = app(\App\Commercial\CommercialAccess::class);
        if ($access->legacy()) return $operation();
        return $access->runInternal(app(TenantContext::class)->requireId(), 'continuity', $operation);
    }
}
