<?php

namespace App\Commercial;

use App\Identity\CaonaIdentityClient;
use App\Models\TenantCommercialAccount;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class CommercialCoreClient
{
    public function __construct(private CaonaIdentityClient $identity) {}

    public function call(TenantCommercialAccount $account, string $tenant, User $owner,
        #[\SensitiveParameter] string $token, string $action, ?string $offer = null, ?string $key = null, ?array $transfer = null): array
    {
        $mode = CommercialEnvironment::value();
        $secret = config($mode === 'live' ? 'commercial.live_action_key' : 'commercial.proof_key');
        if (!CommercialEnvironment::actionsAvailable()
            || ($mode === 'live' && !in_array($action, ['bind', 'catalog', 'status', 'checkout', 'checkout-status', 'portal'], true))
            || !is_string($secret) || strlen($secret) < 32 || !$owner->isFederated()) {
            throw new CommercialFailure('commercial_disabled');
        }
        try {
            $origin = $this->identity->configuration()['origin'];
        } catch (\App\Identity\IdentityFailure) {
            throw new CommercialFailure('commercial_disabled');
        }
        $proof = [
            'app' => config('commercial.app'), 'tenant' => $tenant, 'owner' => $owner->caona_user_id,
            'environment' => $mode, 'action' => $action, 'offer' => $offer, 'key' => $key,
            'revision' => $account->owner_revision, 'exp' => now()->addSeconds(45)->timestamp,
        ] + ($transfer ?? []);
        $encoded = CaonaIdentityClient::base64url(json_encode($proof, JSON_THROW_ON_ERROR));
        $headers = ['X-Caona-Workspace-Proof' => $encoded.'.'.hash_hmac('sha256', $encoded, $secret)];
        if ($key !== null) $headers['Idempotency-Key'] = $key;
        try {
            $response = Http::acceptJson()->asJson()->withToken($token)->withHeaders($headers)
                ->withoutRedirecting()->connectTimeout(2)->timeout(8)
                ->post($origin.'/api/v1/workspaces/'.config('commercial.app').'/'.$tenant.'/'.$mode.'/'.$action,
                    $transfer ?? ($offer === null ? (object) [] : ['offer_id' => $offer]));
        } catch (ConnectionException) {
            throw new CommercialFailure();
        }
        if (!$response->successful()) {
            $code = $response->json('error.code');
            $reason = in_array($code, ['coverage_too_close', 'tax_configuration_required', 'portal_configuration_required',
                'workspace_transfer_pending', 'subscription_exists', 'offer_unavailable', 'exception_active',
                'catalog_unavailable', 'billing_unavailable'], true) ? $code : match ($response->status()) {
                401, 403 => 'core_forbidden',
                409 => 'core_conflict',
                422 => 'offer_unavailable',
                default => 'core_unavailable',
            };
            throw new CommercialFailure($reason);
        }
        $data = $response->json('data');
        if (!is_array($data)) throw new CommercialFailure('invalid_core_response');
        return $data;
    }
}
