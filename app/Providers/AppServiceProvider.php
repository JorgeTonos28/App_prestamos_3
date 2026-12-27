<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Tenancy\TenantContext::class);
        $this->app->scoped(\App\Commercial\CommercialAccess::class);
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\Gate::policy(\App\Models\TenantMembership::class, \App\Policies\TenantMembershipPolicy::class);
        foreach ([\App\Models\Client::class, \App\Models\Loan::class, \App\Models\Payment::class] as $model) {
            \Illuminate\Support\Facades\Gate::policy($model, \App\Policies\TenantResourcePolicy::class);
        }
    }
}
