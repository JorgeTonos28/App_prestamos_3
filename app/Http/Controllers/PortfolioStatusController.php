<?php

namespace App\Http\Controllers;

use App\Commercial\CommercialAccess;
use App\Commercial\CommercialAudit;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class PortfolioStatusController extends Controller
{
    public function show(CommercialAccess $access)
    {
        $tenant = app(TenantContext::class)->requireId();
        $mode = $access->decision($tenant);
        abort_if($mode === 'blocked', 403);
        request()->attributes->set('commercial_state', $mode);
        $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', 'sandbox')->first();
        return Inertia::render('Commercial/Status', [
            'mode' => $mode, 'coveredUntil' => $account?->covered_until?->toIso8601String(),
            'graceUntil' => $account?->grace_until?->toIso8601String(),
            'cutoff' => $account?->accrual_suspended_at?->toIso8601String(),
            'reconciliationPending' => $account?->reconciliation_required_at && !$account->reconciliation_confirmed_at,
        ]);
    }

    public function confirm(Request $request, CommercialAccess $access, CommercialAudit $audit)
    {
        $tenant = app(TenantContext::class)->requireId();
        $access->assertWritable($tenant);
        DB::transaction(function () use ($tenant, $request, $access, $audit) {
            Tenant::whereKey($tenant)->lockForUpdate()->firstOrFail();
            abort_unless(TenantMembership::where('tenant_id', $tenant)->where('user_id', $request->user()->id)
                ->where('role', 'owner')->where('status', 'active')->exists(), 403);
            $access->assertWritable($tenant);
            $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', 'sandbox')->lockForUpdate()->firstOrFail();
            abort_unless($account->reconciliation_required_at, 409);
            if (!$account->reconciliation_confirmed_at) {
                $account->update(['reconciliation_confirmed_at' => now()]);
                $audit->record('reconciliation.confirmed', $tenant, $request->user()->id);
            }
        }, 3);
        return redirect()->route('portfolio.status')->with('success', 'Conciliación confirmada.');
    }
}
