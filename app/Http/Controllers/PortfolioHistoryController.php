<?php

namespace App\Http\Controllers;

use App\Commercial\CommercialAccess;
use App\Commercial\HistoricalPortfolio;
use App\Models\TenantCommercialAccount;
use App\Tenancy\TenantCapabilities;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PortfolioHistoryController extends Controller
{
    public function __construct(private CommercialAccess $access, private HistoricalPortfolio $history) {}

    private function scope(Request $request, string $kind, bool $export = false): array
    {
        $cap = match ($kind) {
            'clients' => 'clients.view',
            'loans', 'payments', 'ledger', 'contracts' => 'loans.view',
            default => abort(404),
        };
        $membership = $request->attributes->get('tenant_membership');
        abort_unless($membership && TenantCapabilities::allows($membership->role, $cap)
            && (!$export || TenantCapabilities::allows($membership->role, 'exports.download')), 403);
        $tenant = app(TenantContext::class)->requireId();
        $mode = $this->access->decision($tenant);
        $request->attributes->set('commercial_state', $mode);
        abort_unless(in_array($mode, ['suspended','archived','reactivating','core_unavailable','sync_pending'], true), 423);
        $account = TenantCommercialAccount::where('tenant_id', $tenant)->where('environment', \App\Commercial\CommercialEnvironment::value())->firstOrFail();
        $cutoff = $account->accrual_suspended_at;
        abort_unless($cutoff, 423);
        return [$this->history->snapshot($tenant, $cutoff), $cutoff];
    }

    public function index(Request $request, string $kind)
    {
        [$snapshot, $cutoff] = $this->scope($request, $kind);
        abort_unless(in_array($kind, ['clients','loans'], true), 404);
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $records = $this->history->records($snapshot, $kind);
        if ($search !== '') $records = array_values(array_filter($records, function ($row) use ($search) {
            $text = implode(' ', array_filter([$row['client_code'] ?? '', $row['code'] ?? '', $row['first_name'] ?? '', $row['last_name'] ?? '', $row['national_id'] ?? '']));
            return str_contains(mb_strtolower($text), $search);
        }));
        return Inertia::render('History/Index', compact('kind','records','search') + ['cutoff' => $cutoff->toIso8601String()]);
    }

    public function show(Request $request, string $kind, int $id)
    {
        [$snapshot, $cutoff] = $this->scope($request, $kind);
        abort_unless(in_array($kind, ['clients','loans'], true), 404);
        $record = $this->history->records($snapshot, $kind, $id)[0] ?? null;
        abort_unless($record, 404);
        $related = [];
        if ($kind === 'clients' && TenantCapabilities::allows($request->attributes->get('tenant_membership')->role, 'loans.view')) {
            $related['loans'] = array_values(array_filter($this->history->records($snapshot, 'loans'), fn ($r) => (int) $r['client_id'] === $id));
        }
        if ($kind === 'loans') {
            $related['payments'] = array_values(array_filter($this->history->records($snapshot, 'payments'), fn ($r) => (int) $r['loan_id'] === $id));
            $related['ledger'] = array_values(array_filter($this->history->records($snapshot, 'ledger'), fn ($r) => (int) $r['loan_id'] === $id));
        }
        return Inertia::render('History/Show', compact('kind','record','related') + ['cutoff' => $cutoff->toIso8601String()]);
    }

    public function export(Request $request, string $kind)
    {
        [$snapshot, $cutoff] = $this->scope($request, $kind, true);
        abort_if($kind === 'contracts', 404);
        $records = $this->history->records($snapshot, $kind);
        return response()->streamDownload(function () use ($records) {
            foreach ($records as $record) echo json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
        }, 'presto-'.$kind.'-'.$cutoff->format('Y-m-d').'.jsonl', [
            'Content-Type' => 'application/x-ndjson; charset=UTF-8', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function contract(Request $request, int $id)
    {
        [$snapshot] = $this->scope($request, 'contracts', true);
        $record = $this->history->records($snapshot, 'contracts', $id)[0] ?? null;
        abort_unless($record, 404);
        return response($record['content'], 200, ['Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="contrato-'.$id.'.txt"', 'Cache-Control' => 'private, no-store']);
    }
}
