<?php

namespace App\Http\Middleware;

use App\Models\TenantMembership;
use App\Tenancy\TenantCapabilities;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ResolveTenant
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (!config('tenancy.enabled')) return $next($request);
        $user = $request->user();
        abort_unless($user, 401);
        $memberships = TenantMembership::with('tenant')->where('user_id', $user->id)
            ->where('status', 'active')->whereHas('tenant', fn ($q) => $q->where('status', 'active'));
        $selected = $request->session()->get('tenant_id');
        $membership = $selected ? (clone $memberships)->where('tenant_id', $selected)->first() : null;
        if (!$membership && !$selected) $membership = (clone $memberships)->count() === 1 ? $memberships->first() : null;
        if (!$membership) return $request->expectsJson()
            ? abort(403) : redirect()->route('tenants.index');

        $capability = TenantCapabilities::forRoute($request->route()?->getName());
        abort_unless($capability, 403);
        Gate::authorize('access', [$membership, $capability]);

        // A stale tab must never write to the newly selected portfolio.
        if (!in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $intent = (string) $request->header('X-Presto-Tenant', '');
            abort_unless($intent !== '' && hash_equals($membership->tenant->public_id, $intent), 409, 'La cartera cambió. Recarga la página.');
        }

        $request->session()->put('tenant_id', $membership->tenant_id);
        $request->attributes->set('tenant_membership', $membership);
        $request->attributes->set('tenant_role', $membership->role);
        $request->attributes->set('tenant_public_id', $membership->tenant->public_id);
        $request->attributes->set('tenant_capability', $capability);
        return app(TenantContext::class)->run($membership->tenant_id, fn () => $next($request));
    }
}