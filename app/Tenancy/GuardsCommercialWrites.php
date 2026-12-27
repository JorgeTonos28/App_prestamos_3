<?php

namespace App\Tenancy;

use App\Commercial\CommercialAccess;
use Illuminate\Database\Eloquent\Model;

trait GuardsCommercialWrites
{
    protected static function bootGuardsCommercialWrites(): void
    {
        $guard = static function (Model $model): void {
            if (!app(CommercialAccess::class)->legacy() && $model->tenant_id !== null
                && (int) $model->tenant_id !== app(TenantContext::class)->id()) {
                throw new \App\Commercial\CommercialWriteDenied('tenant_required');
            }
            app(CommercialAccess::class)->assertMutation($model);
        };
        static::saving($guard);
        static::deleting($guard);
    }
}
