<?php

namespace App\Http\Controllers;

use App\Commercial\CommercialFailure;
use App\Commercial\WorkspaceCommercialService;
use App\Identity\CaonaIdentityClient;
use App\Models\CommercialOwnerTransfer;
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
        $commercial = TenantCommercialAccount::whereIn('tenant_id', $ids)->where('environment', \App\Commercial\CommercialEnvironment::value())->get()->keyBy('tenant_id');
        $transfers = CommercialOwnerTransfer::whereIn('commercial_account_id', $commercial->pluck('id'))
            ->where('state', 'pending')->get()->keyBy('commercial_account_id');
        $members = TenantMembership::whereIn('tenant_id', $ids)->where('role', 'owner')->where('status', 'active')
            ->with('user:id,name')->get()->groupBy('tenant_id');
        $tenants = [];
        $owners = [];
        $accounts->through(function ($tenant) use ($commercial, $transfers, $members, &$tenants, &$owners) {
            $account = $commercial->get($tenant->id);
            $transfer = $account ? $transfers->get($account->id) : null;
            $ownerIds = $members->get($tenant->id, collect())->pluck('user_id');
            $tenants[$tenant->id] = $tenant->name;
            $owners[$tenant->id] = $members->get($tenant->id, collect())->pluck('user.name')->filter()->values();
            return [
                'id' => $tenant->id, 'tenant_id' => $tenant->id, 'public_id' => $tenant->public_id, 'owner_user_id' => $account?->owner_user_id,
                'can_admin_reconcile' => $transfer && !$ownerIds->contains($transfer->from_user_id) && !$ownerIds->contains($transfer->to_user_id),
                'core_account_id' => $account?->core_account_id, 'core_organization_id' => $account?->core_organization_id,
                'state' => !$account ? 'unlinked' : ($account->valid_until && $account->valid_until->isFuture() ? $account->state : 'unknown'),
                'covered_until' => $account?->valid_until?->isFuture() ? $account->covered_until : null,
                'verified_at' => $account?->verified_at, 'valid_until' => $account?->valid_until,
                'last_error' => $account?->last_error, 'owner_revision' => $account?->owner_revision,
            ];
        });
        $events = CommercialEvent::latest('id')->limit(50)->get(['id', 'tenant_id', 'actor_user_id', 'event', 'details', 'created_at']);
        $recoveryRequests = \App\Models\PortfolioDataRecoveryRequest::where('state', 'pending')
            ->where('expires_at', '>', now())->orderBy('created_at')->limit(100)
            ->get(['id','tenant_id','owner_user_id','reference','purpose','expires_at']);
        return Inertia::render('Commercial/Platform', compact('accounts', 'tenants', 'owners', 'events', 'recoveryRequests'));
    }

    public function reconcile(Request $request, string $tenant, WorkspaceCommercialService $service, CaonaIdentityClient $identity)
    {
        $actor = $request->user();
        abort_unless(config('commercial.enabled') === true && $actor?->isFederated()
            && PlatformOperator::where('user_id', $actor->id)->where('active', true)->exists(), 403);
        $reference = $request->validate(['reference' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{3,120}$/D']])['reference'];
        $credentials = $identity->open($request->session()->get(CaonaIdentityClient::SESSION));
        abort_unless($credentials && hash_equals($actor->caona_user_id, $credentials['subject']), 401);
        $portfolio = Tenant::where('public_id', $tenant)->firstOrFail();
        try {
            $result = $service->reconcile($portfolio, $actor, $credentials['token'], $reference);
            return redirect()->route('platform.commercial')->with('success', 'Conciliación registrada: '.$result->state);
        } catch (CommercialFailure) {
            return redirect()->route('platform.commercial')->with('error', 'No se pudo conciliar la transferencia.');
        }
    }
}
