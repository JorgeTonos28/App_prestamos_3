<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Model;
use LogicException;

trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);
        static::saving(function (Model $model): void {
            if (! config('tenancy.enabled')) {
                return;
            }
            $id = app(TenantContext::class)->requireId();
            if (($model->tenant_id !== null && (int) $model->tenant_id !== $id)
                || ($model->exists && $model->isDirty('tenant_id'))) {
                throw new LogicException('Cross-tenant write denied.');
            }
            $model->tenant_id = $id;
            TenantRelations::validate($model, $id);
        });
    }
}
