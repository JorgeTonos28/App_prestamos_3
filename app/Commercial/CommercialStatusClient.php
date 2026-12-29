<?php

namespace App\Commercial;

use App\Identity\CaonaIdentityClient;
use Illuminate\Support\Facades\Http;

class CommercialStatusClient
{
    public function status(string $tenant, string $environment = 'sandbox'): array
    {
        $origin = config('caona.origin');
        if ($environment !== CommercialEnvironment::value()) throw new CommercialFailure('commercial_disabled');
        $key = config($environment === 'live' ? 'commercial.live_status_key' : 'commercial.status_key');
        if (config('commercial.enabled') !== true || !is_string($origin)
            || !preg_match('~^https://[A-Za-z0-9.-]+(?::[0-9]{1,5})?$~D', $origin)
            || !filter_var($origin, FILTER_VALIDATE_URL) || !is_string($key) || strlen($key) < 32) {
            throw new CommercialFailure('core_unavailable');
        }
        $proof = CaonaIdentityClient::base64url(json_encode([
            'app' => config('commercial.app'), 'tenant' => $tenant, 'environment' => $environment,
            'scope' => 'workspaces:status:read', 'exp' => now()->addSeconds(30)->timestamp,
        ], JSON_THROW_ON_ERROR));
        try {
            $response = Http::acceptJson()->withHeaders(['X-Caona-Workspace-Status' => $proof.'.'.hash_hmac('sha256', $proof, $key)])
                ->withoutRedirecting()->connectTimeout(2)->timeout(5)->withBody('', 'application/json')
                ->post($origin.'/api/v1/workspaces/'.config('commercial.app').'/'.$tenant.'/'.$environment.'/status-service');
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new CommercialFailure('core_unavailable');
        }
        if (!$response->successful() || !is_array($response->json('data'))) throw new CommercialFailure('core_unavailable');
        return $response->json('data');
    }
}
