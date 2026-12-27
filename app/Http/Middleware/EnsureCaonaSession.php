<?php

namespace App\Http\Middleware;

use App\Identity\CaonaIdentityClient;
use App\Identity\IdentityFailure;
use App\Identity\LocalSessionRevocations;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureCaonaSession
{
    public function __construct(private CaonaIdentityClient $core, private LocalSessionRevocations $revocations) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();
        if (!config('caona.enabled')) {
            if ($user?->isFederated()) return $this->end($request);
            return $next($request);
        }

        $credentials = $this->core->open($request->session()->get(CaonaIdentityClient::SESSION));
        if (!$user?->isFederated() || !$credentials
            || !hash_equals($user->caona_user_id, $credentials['subject'])
            || $this->revocations->contains($credentials['token'])) return $this->end($request);

        try {
            $profile = $this->core->profile($credentials['token']);
            if (!hash_equals($credentials['subject'], $profile->id)
                || !hash_equals($credentials['account_id'], $profile->accountId)) return $this->end($request);
        } catch (IdentityFailure $failure) {
            if ($failure->unavailable) abort(503, 'No se pudo verificar la identidad. Intenta de nuevo.');
            return $this->end($request);
        }

        // A concurrent logout may have completed while Core was being queried.
        if ($this->revocations->contains($credentials['token'])) return $this->end($request);

        $request->attributes->set('caona_profile', $profile);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        return $response;
    }

    private function end(Request $request): mixed
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return $request->expectsJson() ? response()->json(['message' => 'Identity required.'], 401)
            : redirect()->route('login');
    }
}
