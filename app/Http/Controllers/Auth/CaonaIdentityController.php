<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Identity\CaonaIdentityClient;
use App\Identity\CoreProfile;
use App\Identity\IdentityAudit;
use App\Identity\IdentityFailure;
use App\Identity\LocalIdentityLinker;
use App\Identity\LocalSessionRevocations;
use App\Identity\RevocationResult;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class CaonaIdentityController extends Controller
{
    public function __construct(
        private CaonaIdentityClient $core,
        private LocalIdentityLinker $linker,
        private IdentityAudit $audit,
        private LocalSessionRevocations $revocations,
    ) {}

    public function start(Request $request, string $intent = 'login'): Response
    {
        abort_unless(config('caona.enabled'), 404);
        abort_if(Auth::check(), 409);
        abort_unless(in_array($intent, ['login', 'register', 'recover', 'google', 'switch'], true), 404);
        abort_if($intent === 'google' && !config('caona.google_enabled'), 404);
        $state = CaonaIdentityClient::base64url(random_bytes(32));
        $verifier = CaonaIdentityClient::base64url(random_bytes(64));
        try {
            $url = $this->core->authorizationUrl($state, $verifier, $intent);
        } catch (IdentityFailure) {
            return $this->failed();
        }
        $request->session()->forget(CaonaIdentityClient::PENDING);
        $request->session()->put(CaonaIdentityClient::FLOW, [
            'state_hash' => hash('sha256', $state),
            'verifier' => encrypt($verifier),
            'expires_at' => now()->timestamp + (int) config('caona.flow_ttl', 300),
        ]);
        return $request->header('X-Inertia') ? Inertia::location($url) : redirect()->away($url);
    }

    public function callback(Request $request): Response
    {
        abort_unless(config('caona.enabled'), 404);
        abort_if(Auth::check(), 409);
        $flow = $request->session()->get(CaonaIdentityClient::FLOW);
        $state = $request->query('state');
        if (!is_array($flow) || ($flow['expires_at'] ?? 0) <= now()->timestamp
            || !is_string($state) || strlen($state) > 128 || !is_string($flow['state_hash'] ?? null)
            || !hash_equals($flow['state_hash'], hash('sha256', $state))) {
            return $this->failed();
        }
        $request->session()->forget(CaonaIdentityClient::FLOW);
        $code = $request->query('code');
        if ($request->query('error') !== null || !is_string($code) || $code === '' || strlen($code) > 8192) {
            return $this->failed();
        }
        try {
            $verifier = decrypt($flow['verifier']);
            if (!is_string($verifier)) return $this->failed();
            $credentials = $this->core->exchange($code, $verifier);
            $profile = $this->core->profile($credentials['token']);
        } catch (IdentityFailure|\Illuminate\Contracts\Encryption\DecryptException) {
            return $this->failed();
        }
        $request->session()->regenerate(true);
        $user = $this->linker->find($profile);
        if ($user) return $this->login($request, $user, $credentials, $profile);
        $request->session()->put(CaonaIdentityClient::PENDING, [
            'credentials' => $this->core->seal($credentials, $profile),
            'subject' => $profile->id,
            'expires_at' => now()->timestamp + (int) config('caona.flow_ttl', 300),
        ]);
        return redirect()->route('identity.complete');
    }

    public function complete(Request $request): Response
    {
        $profile = $this->pendingProfile($request);
        if (!$profile) return $this->failed();
        return Inertia::render('Identity/Complete', ['email' => $profile->email])->toResponse($request);
    }

    public function link(Request $request): Response
    {
        $profile = $this->pendingProfile($request);
        if (!$profile) return $this->failed();
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
            'confirm' => ['accepted'],
        ]);
        $user = $this->linker->link($profile, $data['email'], $data['password']);
        if (!$user) {
            $this->audit->record('identity.link_rejected', details: ['method' => 'dual_proof']);
            return back()->withErrors(['email' => 'No se pudo vincular la cuenta local. Comprueba los datos.']);
        }
        return $this->finishPending($request, $user, $profile);
    }

    public function create(Request $request): Response
    {
        $profile = $this->pendingProfile($request);
        if (!$profile) return $this->failed();
        $request->validate(['confirm' => ['accepted']]);
        $user = $this->linker->create($profile);
        if (!$user) return back()->withErrors(['confirm' => 'Ya existe una cuenta local. Utiliza la opción de vinculación.']);
        return $this->finishPending($request, $user, $profile);
    }

    public function logout(Request $request): Response
    {
        $userId = $request->user()?->id;
        $credentials = $this->core->open($request->session()->get(CaonaIdentityClient::SESSION));
        $revocation = null;
        try {
            if ($credentials) {
                // Persist the local denial first, even when Core is unavailable.
                $this->revocations->revoke($credentials['token'], $credentials['expires_at']);
                try { $revocation = $this->core->revoke($credentials['token']); } catch (IdentityFailure) { $revocation = RevocationResult::Failed; }
            }
        } finally {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        if ($userId) {
            try {
                $this->audit->record('identity.signed_out', $userId, details: [
                    'method' => $revocation?->value ?? 'local_only',
                ]);
            } catch (\Throwable) {
                \Illuminate\Support\Facades\Log::warning('identity.logout.audit_failed');
            }
        }
        return redirect()->route('identity.signed-out');
    }

    public function signedOut(Request $request): Response
    {
        $coreUrl = null;
        try { $coreUrl = $this->core->configuration()['origin'].'/'; } catch (IdentityFailure) {}
        return Inertia::render('Identity/SignedOut', ['coreUrl' => $coreUrl])->toResponse($request);
    }

    private function pendingProfile(Request $request): ?CoreProfile
    {
        abort_if(Auth::check(), 409);
        $pending = $request->session()->get(CaonaIdentityClient::PENDING);
        $credentials = is_array($pending) ? $this->core->open($pending['credentials'] ?? null) : null;
        if (!$credentials || ($pending['expires_at'] ?? 0) <= now()->timestamp) {
            $request->session()->forget(CaonaIdentityClient::PENDING);
            return null;
        }
        try {
            $profile = $this->core->profile($credentials['token']);
            if (!is_string($pending['subject'] ?? null) || !hash_equals($pending['subject'], $profile->id)
                || !hash_equals($credentials['subject'], $profile->id)
                || !hash_equals($credentials['account_id'], $profile->accountId)) return null;
            return $profile;
        } catch (IdentityFailure) {
            return null;
        }
    }

    private function finishPending(Request $request, User $user, CoreProfile $profile): Response
    {
        $credentials = $this->core->open($request->session()->get(CaonaIdentityClient::PENDING)['credentials'] ?? null);
        if (!$credentials) return $this->failed();
        $request->session()->forget(CaonaIdentityClient::PENDING);
        return $this->login($request, $user, $credentials, $profile);
    }

    private function login(Request $request, User $user, array $credentials, CoreProfile $profile): Response
    {
        Auth::login($user);
        $request->session()->regenerate(true);
        $request->session()->forget(['tenant_id', CaonaIdentityClient::PENDING, CaonaIdentityClient::FLOW]);
        $request->session()->put(CaonaIdentityClient::SESSION, $this->core->seal($credentials, $profile));
        $this->audit->record('identity.signed_in', $user->id);
        return redirect()->route($request->session()->has('caona.invitation') ? 'invitations.review' : 'tenants.index');
    }

    private function failed(): Response
    {
        return redirect()->route('login')->with('error', 'No se pudo validar la sesión de Caona. Intenta de nuevo.');
    }
}
