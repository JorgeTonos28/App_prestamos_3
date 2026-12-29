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
    private const OPERATIONAL = [
        'dashboard', 'clients.create', 'clients.edit', 'loans.create', 'loans.legal',
        'loans.legal-summary', 'loans.calculate-amortization', 'loans.calculate-installment',
        'settings.edit', 'settings.sms', 'settings.sms.balance',
    ];
    private const HISTORY = ['clients.index', 'clients.show', 'loans.index', 'loans.show', 'loans.legal-contract'];

    public function __construct(private CommercialAccess $access, private TenantContext $context) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if ($this->access->legacy()) return $next($request);
        $route = $request->route()?->getName();
        if (in_array($route, ['profile.edit', 'profile.update', 'profile.destroy'], true)) return $next($request);
        $tenant = $this->context->requireId();
        $state = $this->access->decision($tenant);
        $request->attributes->set('commercial_state', $state);
        $request->attributes->set('commercial_covered_until', TenantCommercialAccount::where('tenant_id', $tenant)
            ->where('environment', \App\Commercial\CommercialEnvironment::value())->value('covered_until'));
        if ($state === 'blocked') throw new CommercialWriteDenied('blocked');
        if ($route === 'tenant.assets.show') {
            if (in_array($state, ['active','grace'], true)) return $next($request);
            throw new CommercialWriteDenied($state);
        }
        if (in_array($route, self::HISTORY, true)) {
            if (in_array($state, ['active','grace'], true)) return $next($request);
            if (in_array($state, ['suspended','archived','reactivating'], true) ||
                (in_array($state, ['core_unavailable','sync_pending'], true) && TenantCommercialAccount::where('tenant_id', $tenant)
                    ->where('environment', \App\Commercial\CommercialEnvironment::value())->whereNotNull('accrual_suspended_at')->exists())) {
                $kind = str_starts_with($route, 'clients.') ? 'clients' : 'loans';
                $resource = $request->route($kind === 'clients' ? 'client' : 'loan');
                if ($route === 'loans.legal-contract') return redirect()->route('history.contract', ['id' => $resource->id]);
                return $resource ? redirect()->route('history.show', ['kind' => $kind, 'id' => $resource->id])
                    : redirect()->route('history.index', ['kind' => $kind]);
            }
            throw new CommercialWriteDenied($state);
        }
        if (in_array($route, self::OPERATIONAL, true)) {
            if (in_array($state, ['active','grace'], true)) return $next($request);
            if ($route === 'dashboard' && !$request->expectsJson()) return redirect()->route('portfolio.status');
            throw new CommercialWriteDenied($state);
        }
        if ($route === 'sms.send') {
            $this->access->assertMessaging($tenant);
            return $next($request);
        }
        if (!in_array($route, self::WRITES, true)) throw new CommercialWriteDenied('unclassified_route');
        try {
            return $this->access->run($tenant, function () use ($next, $request) {
                $response = $next($request);
                if ($response->getStatusCode() >= 400) throw new HttpResponseException($response);
                return $response;
            });
        } catch (HttpResponseException $error) {
            return $error->getResponse();
        }
    }
}
