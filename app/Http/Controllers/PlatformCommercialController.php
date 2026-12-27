<?php

namespace App\Http\Controllers;

use App\Models\CommercialEvent;
use App\Models\PlatformOperator;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PlatformCommercialController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(config('commercial.enabled') === true && $request->user()?->isFederated()
            && PlatformOperator::where('user_id', $request->user()->id)->where('active', true)->exists(), 403);

        // This query deliberately contains commercial metadata only.
        $accounts = Tenant::query()->orderByDesc('id')->paginate(25, ['id', 'public_id', 'name', 'status']);
        $ids = $accounts->getCollection()->pluck('id');
        $commercial = TenantCommercialAccount::whereIn('tenant_id', $ids)->where('environment', 'sandbox')->get()->keyBy('tenant_id');
        $members = TenantMembership::whereIn('tenant_id', $ids)->where('role', 'owner')->where('status', 'active')
            ->with('user:id,name')->get()->groupBy('tenant_id');
        $tenants = [];
        $owners = [];
        $accounts->through(function ($tenant) use ($commercial, $members, &$tenants, &$owners) {
            $account = $commercial->get($tenant->id);
            $tenants[$tenant->id] = $tenant->name;
            $owners[$tenant->id] = $members->get($tenant->id, collect())->pluck('user.name')->filter()->values();
            return [
                'id' => $tenant->id, 'tenant_id' => $tenant->id, 'owner_user_id' => $account?->owner_user_id,
                'core_account_id' => $account?->core_account_id, 'core_organization_id' => $account?->core_organization_id,
                'state' => !$account ? 'unlinked' : ($account->valid_until && $account->valid_until->isFuture() ? $account->state : 'unknown'),
                'covered_until' => $account?->valid_until?->isFuture() ? $account->covered_until : null,
                'verified_at' => $account?->verified_at, 'valid_until' => $account?->valid_until,
                'last_error' => $account?->last_error, 'owner_revision' => $account?->owner_revision,
            ];
        });
        $events = CommercialEvent::latest('id')->limit(50)->get(['id', 'tenant_id', 'actor_user_id', 'event', 'details', 'created_at']);
        return Inertia::render('Commercial/Platform', compact('accounts', 'tenants', 'owners', 'events'));
    }
}
