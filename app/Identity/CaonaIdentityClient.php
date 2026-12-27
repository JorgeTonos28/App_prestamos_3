<?php

namespace App\Identity;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CaonaIdentityClient
{
    public const SESSION = 'caona.credentials';
    public const FLOW = 'caona.oauth_flow';
    public const PENDING = 'caona.pending_identity';

    public function authorizationUrl(string $state, string $verifier, string $intent): string
    {
        $config = $this->configuration();
        $params = [
            'client_id' => $config['client_id'],
            'redirect_uri' => $config['callback'],
            'response_type' => 'code',
            'scope' => $this->requestedScopes(),
            'state' => $state,
            'code_challenge' => self::base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ];
        $prompt = ['register' => 'create', 'recover' => 'recover', 'google' => 'google', 'switch' => 'login'][$intent] ?? null;
        if ($prompt !== null) $params['prompt'] = $prompt;

        return $config['origin'].'/oauth/authorize?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{token: string, expires_at: int} */
    public function exchange(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): array
    {
        $config = $this->configuration();
        try {
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->post($config['origin'].'/oauth/token', [
                    'grant_type' => 'authorization_code',
                    'client_id' => $config['client_id'],
                    'client_secret' => $config['client_secret'],
                    'redirect_uri' => $config['callback'],
                    'code' => $code,
                    'code_verifier' => $verifier,
                ]);
        } catch (ConnectionException) {
            throw new IdentityFailure(true);
        }
        if (!$response->successful()) throw new IdentityFailure($response->serverError() || $response->status() === 429);
        $body = $response->json();
        $token = is_array($body) ? ($body['access_token'] ?? null) : null;
        $expires = is_array($body) ? ($body['expires_in'] ?? null) : null;
        $type = is_array($body) ? ($body['token_type'] ?? null) : null;
        // OAuth may omit scope when it is identical to the requested scope.
        $scope = is_array($body) ? ($body['scope'] ?? $this->requestedScopes()) : null;
        $actual = is_string($scope) ? explode(' ', $scope) : [];
        $expected = explode(' ', $this->requestedScopes());
        sort($actual);
        sort($expected);
        if (!is_string($token) || $token === '' || strlen($token) > 16384 || preg_match('/[\r\n\s]/', $token)
            || !is_int($expires) || $expires < 1 || !is_string($type) || strcasecmp($type, 'Bearer') !== 0
            || $actual !== $expected) {
            throw new IdentityFailure();
        }

        // Core currently issues 30-minute access tokens and no refresh tokens.
        return ['token' => $token, 'expires_at' => now()->timestamp + min($expires, 1800)];
    }

    public function profile(#[\SensitiveParameter] string $token): CoreProfile
    {
        $config = $this->configuration();
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->get($config['origin'].'/api/v1/me');
        } catch (ConnectionException) {
            throw new IdentityFailure(true);
        }
        // Only an explicit authentication/authorization denial is conclusive.
        // Redirects, missing routes and other unexpected responses may be transient.
        if (!$response->successful()) throw new IdentityFailure(!in_array($response->status(), [401, 403], true));
        return CoreProfile::fromResponse($response->json());
    }

    public function revoke(#[\SensitiveParameter] string $token): RevocationResult
    {
        $config = $this->configuration();
        try {
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(3)
                ->post($config['origin'].'/oauth/revoke', [
                    'client_id' => $config['client_id'],
                    'client_secret' => $config['client_secret'],
                    'token' => $token,
                ]);
            // Core returns an empty 200 even for an unknown token. This acknowledges
            // the request and does not prove that a particular token was revoked.
            if ($response->status() === 200 && $response->body() === '') return RevocationResult::Acknowledged;
            if ($response->clientError() && $response->status() !== 429) return RevocationResult::Failed;
            return RevocationResult::Unknown;
        } catch (ConnectionException) {
            // The server may have processed the request before the connection failed.
            return RevocationResult::Unknown;
        }
    }

    public function configuration(): array
    {
        $origin = config('caona.origin');
        $callback = config('caona.callback');
        $id = config('caona.client_id');
        $secret = config('caona.client_secret');
        $driver = config('session.driver');
        if (!config('caona.enabled') || !is_string($origin) || !preg_match('~^https://[A-Za-z0-9.-]+(?::[0-9]{1,5})?$~D', $origin)
            || !filter_var($origin, FILTER_VALIDATE_URL) || !is_string($callback)
            || !preg_match('~^https://[A-Za-z0-9.-]+(?::[0-9]{1,5})?/auth/caona/callback$~D', $callback)
            || !filter_var($callback, FILTER_VALIDATE_URL) || !is_string($id) || !Str::isUuid($id)
            || !is_string($secret) || $secret === '' || strlen($secret) > 72
            || !in_array($driver, ['database', 'redis', 'file', 'memcached'], true) && !($driver === 'array' && app()->environment('testing'))
            || config('session.domain') !== null || config('session.http_only') !== true
            || config('session.same_site') !== 'lax'
            || (!app()->environment('local', 'testing') && config('session.secure') !== true)) {
            throw new IdentityFailure(true);
        }

        return ['origin' => $origin, 'callback' => $callback, 'client_id' => $id, 'client_secret' => $secret];
    }

    public function requestedScopes(): string
    {
        return config('commercial.enabled') === true
            ? 'read:me billing:read billing:write billing:portal'
            : 'read:me';
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @param array{token: string, expires_at: int} $credentials */
    public function seal(array $credentials, CoreProfile $profile): string
    {
        return Crypt::encryptString(json_encode(array_merge($credentials, [
            'subject' => $profile->id, 'account_id' => $profile->accountId,
        ]), JSON_THROW_ON_ERROR));
    }

    public function open(mixed $sealed): ?array
    {
        if (!is_string($sealed) || strlen($sealed) > 32768) return null;
        try {
            $data = json_decode(Crypt::decryptString($sealed), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($data) || !is_string($data['token'] ?? null) || $data['token'] === ''
            || strlen($data['token']) > 16384 || !is_int($data['expires_at'] ?? null)
            || $data['expires_at'] <= now()->timestamp
            || !CoreProfile::validId($data['subject'] ?? null)
            || !CoreProfile::validId($data['account_id'] ?? null)) return null;

        return ['token' => $data['token'], 'expires_at' => $data['expires_at'],
            'subject' => $data['subject'], 'account_id' => $data['account_id']];
    }
}
