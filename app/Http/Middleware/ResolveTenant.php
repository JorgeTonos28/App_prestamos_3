<?php
namespace App\Http\Middleware;
use App\Models\TenantMembership;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;

class ResolveTenant
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (!config('tenancy.enabled')) return $next($request);
        $user = $request->user();
        abort_unless($user, 401);
        $memberships = TenantMembership::where('user_id', $user->id)->where('status', 'active')
            ->whereHas('tenant', fn ($q) => $q->where('status', 'active'));
        $selected = $request->session()->get('tenant_id');
        $membership = $selected ? (clone $memberships)->where('tenant_id', $selected)->first() : null;
        if (!$membership && !$selected) $membership = (clone $memberships)->count() === 1 ? $memberships->first() : null;
        if (!$membership) return redirect()->route('tenants.index');
        $request->session()->put('tenant_id', $membership->tenant_id);
        if ($membership->role === 'reader' && !in_array($request->method(), ['GET','HEAD'], true)) abort(403);
        return app(TenantContext::class)->run($membership->tenant_id, fn () => $next($request));
    }
}
