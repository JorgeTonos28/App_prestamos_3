<?php

namespace App\Http\Controllers;

use App\Models\CommercialEvent;
use App\Models\PlatformOperator;
use App\Models\TenantCommercialAccount;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PlatformCommercialController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(config('commercial.enabled') === true && $request->user()?->isFederated()
            && PlatformOperator::where('user_id', $request->user()->id)->where('active', true)->exists(), 403);

        // This query deliberately contains commercial metadata only.
        $accounts = TenantCommercialAccount::query()->where('environment', 'sandbox')->orderByDesc('id')
            ->paginate(25, ['id', 'tenant_id', 'owner_user_id', 'core_account_id', 'core_organization_id',
                'state', 'covered_until', 'verified_at', 'valid_until', 'last_error', 'owner_revision']);
        $tenants = \App\Models\Tenant::whereIn('id', $accounts->pluck('tenant_id'))->pluck('name', 'id');
        $owners = \App\Models\User::whereIn('id', $accounts->pluck('owner_user_id'))->pluck('name', 'id');
        $events = CommercialEvent::latest('id')->limit(50)->get(['id', 'tenant_id', 'actor_user_id', 'event', 'details', 'created_at']);
        return Inertia::render('Commercial/Platform', compact('accounts', 'tenants', 'owners', 'events'));
    }
}
