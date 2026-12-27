<?php

namespace App\Http\Middleware;

use App\Commercial\CommercialAccess;
use App\Commercial\CommercialWriteDenied;
use App\Models\TenantCommercialAccount;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\HttpResponseException;

class EnforceCommercialAccess
{
    private const WRITES = [
        'clients.store', 'clients.update', 'clients.status', 'clients.destroy', 'loans.store',
        'loans.payments.store', 'loans.payments.destroy', 'loans.cancel', 'loans.archive',
        'loans.adjustments.open', 'loans.adjustments.close', 'loans.legal-fees.store', 'settings.update',
    ];
    private const READS = [
        'dashboard', 'clients.index', 'clients.show', 'clients.create', 'clients.edit', 'loans.index',
        'loans.show', 'loans.create', 'loans.legal', 'loans.legal-contract', 'loans.legal-summary',
        'loans.calculate-amortization', 'loans.calculate-installment', 'settings.edit', 'settings.sms',
        'tenant.assets.show',
    ];

    public function __construct(private CommercialAccess $access, private TenantContext $context) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $access = $this->access;
        $context = $this->context;
        if ($access->legacy()) return $next($request);
        $route = $request->route()?->getName();
        if (in_array($route, ['profile.edit', 'profile.update', 'profile.destroy'], true)) return $next($request);
        if (!in_array($route, [...self::WRITES, ...self::READS, 'sms.send'], true)) {
            throw new CommercialWriteDenied('unclassified_route');
        }
        $tenant = $context->id();
        if (!$tenant) throw new CommercialWriteDenied('tenant_required');
        if (in_array($route, self::READS, true)) {
            $state = $access->decision($tenant);
            $request->attributes->set('commercial_state', $state);
            $request->attributes->set('commercial_covered_until', TenantCommercialAccount::where('tenant_id', $tenant)
                ->where('environment', 'sandbox')->value('covered_until'));
            if ($state === 'blocked') throw new CommercialWriteDenied('blocked');
            return $next($request);
        }
        if ($route === 'sms.send') {
            $access->assertWritable($tenant);
            return $next($request);
        }
        try {
            return $access->run($tenant, function () use ($next, $request) {
                $response = $next($request);
                if ($response->getStatusCode() >= 400) throw new HttpResponseException($response);
                return $response;
            });
        } catch (HttpResponseException $error) {
            return $error->getResponse();
        }
    }
}
