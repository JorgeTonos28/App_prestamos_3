<?php

namespace App\Http\Controllers;

use App\Commercial\PortfolioDataRecovery;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PortfolioDataRecoveryController extends Controller
{
    public function request(Request $request, PortfolioDataRecovery $recovery)
    {
        $data = $request->validate(['reference' => ['required','string','max:120'],
            'purpose' => ['required', Rule::in(['portability','termination','support'])]]);
        $recovery->request(app(TenantContext::class)->requireId(), $request->user(), $data['reference'], $data['purpose']);
        return redirect()->route('portfolio.status')->with('success', 'Solicitud enviada para revisión administrativa.');
    }

    public function approve(Request $request, string $id, PortfolioDataRecovery $recovery)
    {
        $data = $request->validate(['reference' => ['required','string','max:120']]);
        $recovery->approve($id, $request->user(), $data['reference']);
        return redirect()->route('platform.commercial')->with('success', 'Solicitud aprobada para su propietario.');
    }

    public function download(Request $request, string $id, PortfolioDataRecovery $recovery)
    {
        $tenant = app(TenantContext::class)->requireId();
        $owner = $request->user()->id;
        $recovery->consume($tenant, $id, $request->user());
        return response()->streamDownload(fn () => $recovery->stream($tenant, $owner, $id), 'presto-recuperacion-'.$id.'.jsonl', [
            'Content-Type' => 'application/x-ndjson; charset=UTF-8', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
