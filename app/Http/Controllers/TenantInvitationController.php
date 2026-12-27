<?php

namespace App\Http\Controllers;

use App\Identity\CoreProfile;
use App\Identity\TenantInvitations;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class TenantInvitationController extends Controller
{
    public function __construct(private TenantInvitations $invitations) {}

    public function create(Request $request)
    {
        abort_unless(config('caona.enabled'), 404);
        abort_unless($request->expectsJson(), 406);
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['required', Rule::in(TenantInvitations::ROLES)],
        ]);
        $token = $this->invitations->create(app(TenantContext::class)->requireId(), $request->user()->id, $data['email'], $data['role']);
        return response()->json(['token' => $token], 201)->header('Cache-Control', 'no-store, private');
    }

    public function revoke(Request $request, int $invitation)
    {
        abort_unless(config('caona.enabled'), 404);
        $revoked = $this->invitations->revoke(app(TenantContext::class)->requireId(), $request->user()->id, $invitation);
        abort_unless($revoked, 409, 'La invitación ya no está pendiente.');
        return redirect()->route('tenants.members')->with('success', 'Invitación revocada.');
    }

    public function landing()
    {
        abort_unless(config('caona.enabled'), 404);
        return Inertia::render('Identity/InvitationLanding')->toResponse(request())->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store, private');
    }

    public function stage(Request $request)
    {
        abort_unless(config('caona.enabled'), 404);
        // Invitation secrets may only arrive in the POST body, never in a URL.
        abort_if($request->query->has('token'), 404);
        $token = $request->isJson() ? $request->json('token') : $request->request->get('token');
        abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token), 404);
        $request->session()->put('caona.invitation', ['token' => encrypt($token), 'expires_at' => now()->addMinutes(15)->timestamp]);
        return redirect()->route(Auth::check() ? 'invitations.review' : 'login');
    }

    public function review(Request $request)
    {
        abort_unless(config('caona.enabled'), 404);
        $profile = $request->attributes->get('caona_profile');
        abort_unless($profile instanceof CoreProfile, 403);
        $token = $this->token($request);
        return Inertia::render('Identity/Invitation', [
            'invitation' => $token ? $this->invitations->review($token, $profile) : null,
        ]);
    }

    public function respond(Request $request)
    {
        abort_unless(config('caona.enabled'), 404);
        $profile = $request->attributes->get('caona_profile');
        abort_unless($profile instanceof CoreProfile, 403);
        $data = $request->validate(['action' => ['required', Rule::in(['accept', 'reject'])]]);
        $token = $this->token($request);
        $tenantId = $token ? $this->invitations->respond($token, $profile, $request->user()->id, $data['action'] === 'accept') : null;
        $request->session()->forget('caona.invitation');
        if (!$tenantId) return redirect()->route('invitations.review')->with('error', 'La invitación no está disponible para esta identidad.');
        if ($data['action'] === 'accept') {
            $request->session()->put('tenant_id', $tenantId);
            return redirect()->route('dashboard')->with('success', 'Invitación aceptada.');
        }
        return redirect()->route('tenants.index')->with('success', 'Invitación rechazada.');
    }

    private function token(Request $request): ?string
    {
        $pending = $request->session()->get('caona.invitation');
        if (!is_array($pending) || ($pending['expires_at'] ?? 0) <= now()->timestamp || !is_string($pending['token'] ?? null)) return null;
        try { return decrypt($pending['token']); } catch (\Illuminate\Contracts\Encryption\DecryptException) { return null; }
    }
}
