<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $settings = null;
        $loadSettings = function () use (&$settings): array {
            return $settings ??= Schema::hasTable('settings') ? \App\Tenancy\TenantSettings::sharedValues() : [];
        };

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
            ],
            'tenantPublicId' => fn () => $request->attributes->get('tenant_public_id'),
            'tenantRole' => fn () => $request->attributes->get('tenant_role'),
            'commercialEnabled' => fn () => config('commercial.enabled') === true,
            'commercialAccess' => fn () => $request->attributes->get('commercial_state'),
            'commercialCoveredUntil' => fn () => $request->attributes->get('commercial_covered_until'),
            'settings' => function () use ($request, $loadSettings) {
                $values = $loadSettings();
                $mode = $request->attributes->get('commercial_state');
                $operational = in_array($mode, ['active','grace'], true) || app(\App\Commercial\CommercialAccess::class)->legacy();
                // Routes outside the commercial middleware must never share operational settings.
                return $operational ? $values
                    : array_intersect_key($values, array_flip(['app_name','sidebar_logo_height','color_theme']));
            },
            'smsPricing' => fn () => !in_array($request->attributes->get('commercial_state'), ['active','grace'], true)
                && !app(\App\Commercial\CommercialAccess::class)->legacy() ? null : [
                'test_mode' => (bool) config('services.labsmobile.test_mode', true),
                'credit_rate' => (float) (Cache::get((config('tenancy.enabled') && !app(\App\Tenancy\TenantContext::class)->id() ? 'tenant:none:sms' : app(\App\Tenancy\TenantContext::class)->cacheKey('labsmobile.price.DO'))) ?? 0),
                'cost_per_credit_dop' => config('tenancy.enabled')
                    ? \App\Services\SmsTariff::costPerCredit()
                    : max(0, (float) ($loadSettings()['sms_cost_per_credit'] ?? 0)),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
