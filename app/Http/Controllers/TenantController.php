<?php
namespace App\Http\Controllers;
use App\Models\Tenant;
use App\Tenancy\LocalProvisioning;
use App\Models\TenantMembership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class TenantController extends Controller
{
    public function index(Request $request)
    {
        return Inertia::render('Tenants/Index', ['memberships' => TenantMembership::where('user_id', $request->user()->id)
            ->where('status', 'active')->whereHas('tenant', fn ($q) => $q->where('status', 'active'))->with('tenant')->get(),
            'canCreateTenant' => LocalProvisioning::allowed(),
            'canAdministerCommercial' => config('commercial.enabled') === true && $request->user()->isFederated()
                && \App\Models\PlatformOperator::where('user_id', $request->user()->id)->where('active', true)->exists()]);
    }
    public function store(Request $request)
    {
        abort_unless(LocalProvisioning::allowed(), 403);
        $data = $request->validate(['name' => ['required','string','max:255']]);
        $tenant = DB::transaction(function () use ($request, $data) {
            $tenant = Tenant::create($data);
            $tenant->memberships()->create(['user_id' => $request->user()->id, 'role' => 'owner', 'status' => 'active']);
            return $tenant;
        });
        $request->session()->put('tenant_id', $tenant->id);
        return redirect()->route('dashboard');
    }
    public function select(Request $request, string $publicId)
    {
        $membership = TenantMembership::where('user_id', $request->user()->id)->where('status', 'active')
            ->whereHas('tenant', fn ($q) => $q->where('public_id', $publicId)->where('status', 'active'))->firstOrFail();
        $request->session()->put('tenant_id', $membership->tenant_id);
        return redirect()->route('dashboard');
    }
    public function members(Request $request)
    {
        $id = app(\App\Tenancy\TenantContext::class)->requireId();
        abort_unless(TenantMembership::where('tenant_id', $id)->where('user_id', $request->user()->id)->where('status','active')->where('role','owner')->exists(), 403);
        $members = TenantMembership::where('tenant_id', $id)->with('user:id,name,email')->get();
        if ($request->wantsJson()) return response()->json($members);
        $federated = (bool) config('caona.enabled');
        $invitations = $federated ? app(\App\Identity\TenantInvitations::class)->listing($id, $request->user()->id) : [];
        return Inertia::render('Tenants/Members', ['members' => $members, 'canAddMembers' => LocalProvisioning::allowed(),
            'federated' => $federated, 'invitations' => $invitations]);
    }
    public function updateMember(Request $request, int $user)
    {
        $id = app(\App\Tenancy\TenantContext::class)->requireId();
        $data = $request->validate(['role' => ['required', Rule::in(TenantMembership::ROLES)], 'status' => ['required', Rule::in(['active','revoked'])]]);
        DB::transaction(function () use ($id, $request, $user, $data) {
            Tenant::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless(TenantMembership::where('tenant_id',$id)->where('user_id',$request->user()->id)->where('status','active')->where('role','owner')->exists(), 403);
            $member = TenantMembership::where('tenant_id',$id)->where('user_id',$user)->first();
            // Revocation remains available; no role changes or activation without coverage.
            if (!$member || $data['status'] !== 'revoked' || $data['role'] !== $member->role) {
                app(\App\Commercial\CommercialAccess::class)->assertWritable($id);
            }
            if (config('caona.enabled')) {
                abort_unless($member && ($member->status === 'active' || $data['status'] === 'revoked'), 403);
            }
            if (!$member) {
                abort_unless(LocalProvisioning::allowed(), 403);
                abort_unless(\App\Models\User::whereKey($user)->exists(), 404);
            }
            if ($member?->role === 'owner' && $member->status === 'active' && ($data['role'] !== 'owner' || $data['status'] !== 'active')) {
                abort_if(TenantMembership::where('tenant_id',$id)->where('role','owner')->where('status','active')->count() <= 1, 422);
            }
            $updated = TenantMembership::updateOrCreate(['tenant_id'=>$id,'user_id'=>$user], $data);
            if (config('caona.enabled') && $updated->wasChanged()) {
                app(\App\Identity\IdentityAudit::class)->record('membership.updated', $request->user()->id, $id,
                    details: ['role' => $data['role'], 'status' => $data['status'], 'target_user_id' => $user]);
            }
        });
        return $request->wantsJson() ? response()->noContent() : redirect()->route('tenants.members');
    }
}
