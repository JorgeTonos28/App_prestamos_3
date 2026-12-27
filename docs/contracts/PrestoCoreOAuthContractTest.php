<?php

// Run only in a disposable Core checkout with SQLite in memory. Copy this file
// to tests/Feature/Identity/PrestoCoreOAuthContractTest.php in that checkout.
namespace Tests\Feature\Identity;

use App\Enums\CoreAppStatus;
use App\Enums\OAuthClientStatus;
use App\Models\CoreApp;
use App\Models\Identity\PassportClient;
use App\Models\User;
use App\Services\Identity\IdentityJourney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use phpseclib4\Crypt\RSA;
use Tests\TestCase;

class PrestoCoreOAuthContractTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://presto.example.test/auth/caona/callback';
    private const SECRET = 'synthetic-client-secret-only-for-tests';
    private const PASSWORD = 'synthetic-internal-passphrase';

    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || !empty(config('database.connections.sqlite.url'))) {
            throw new \RuntimeException('Contract tests require in-memory SQLite.');
        }
    }

    public function test_browser_switch_and_client_revocation_are_independent(): void
    {
        $key = RSA::createKey(2048);
        config([
            'passport.private_key' => $key->toString('PKCS8'),
            'passport.public_key' => $key->getPublicKey()->toString('PKCS8'),
            'caona.identity.internal.enabled' => true, 'caona.identity.internal.oauth_enabled' => true,
        ]);
        $first = $this->person();
        $second = $this->person();
        $app = CoreApp::factory()->create(['status' => CoreAppStatus::Active, 'environments' => ['development']]);
        $client = PassportClient::query()->forceCreate([
            'name' => 'Presto synthetic client', 'secret' => self::SECRET, 'provider' => 'users',
            'redirect_uris' => [self::CALLBACK], 'grant_types' => ['authorization_code'],
            'scopes' => ['read:me'], 'revoked' => false,
        ]);
        $app->oauthClients()->create([
            'provider' => 'passport', 'status' => OAuthClientStatus::Active, 'environment' => 'development',
            'client_id' => $client->id, 'scopes' => ['read:me'], 'redirect_uris' => [self::CALLBACK],
        ]);
        Auth::guard('core-internal')->login($first);
        $this->withSession(['caona.internal_session_version' => 1, 'caona.auth_source' => 'internal']);
        $verifier = Str::random(64);
        $query = [
            'client_id' => $client->id, 'redirect_uri' => self::CALLBACK, 'scope' => 'read:me',
            'response_type' => 'code', 'state' => Str::random(48), 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ];
        $exchange = function ($authorization) use ($query, $client, $verifier) {
            $location = $authorization->headers->get('Location');
            $this->assertStringStartsWith(self::CALLBACK.'?', $location);
            parse_str(parse_url($location, PHP_URL_QUERY), $values);
            $this->assertSame($query['state'], $values['state']);
            $response = $this->post(route('internal-oauth.token'), [
                'grant_type' => 'authorization_code', 'client_id' => $client->id, 'client_secret' => self::SECRET,
                'redirect_uri' => self::CALLBACK, 'code_verifier' => $verifier, 'code' => $values['code'],
            ])->assertOk()->assertJsonMissingPath('refresh_token')->assertJsonPath('token_type', 'Bearer');
            $this->assertGreaterThan(0, $response->json('expires_in'));
            $this->assertLessThanOrEqual(1800, $response->json('expires_in'));
            return $response->json('access_token');
        };
        $old = $exchange($this->get(route('internal-oauth.authorize', $query))->assertRedirect());
        $this->getJson(route('api.v1.me'), ['Authorization' => 'Bearer '.$old])
            ->assertOk()->assertJsonPath('data.caona_user_id', $first->caona_user_id);
        $this->get(route('internal-oauth.authorize', ['prompt' => 'login'] + $query))->assertRedirect();
        $this->assertGuest('core-internal');
        $login = $this->post(route('internal-identity.login.store', app(IdentityJourney::class)->parameters()), [
            'email' => $second->email, 'password' => self::PASSWORD,
        ])->assertRedirect();
        $new = $exchange($this->get($login->headers->get('Location'))->assertRedirect());
        $this->getJson(route('api.v1.me'), ['Authorization' => 'Bearer '.$new])
            ->assertOk()->assertJsonPath('data.caona_user_id', $second->caona_user_id);
        // A browser account switch leaves the previous client grant valid.
        $this->getJson(route('api.v1.me'), ['Authorization' => 'Bearer '.$old])
            ->assertOk()->assertJsonPath('data.caona_user_id', $first->caona_user_id);
        $revoke = ['client_id' => $client->id, 'client_secret' => self::SECRET, 'token' => $old];
        $this->post(route('internal-oauth.revoke'), $revoke)->assertOk()->assertContent('');
        $this->getJson(route('api.v1.me'), ['Authorization' => 'Bearer '.$old])->assertUnauthorized();
        $this->getJson(route('api.v1.me'), ['Authorization' => 'Bearer '.$new])->assertOk();
        // RFC-style acknowledgement also occurs for an unknown token.
        $this->post(route('internal-oauth.revoke'), ['token' => 'unknown-synthetic-token'] + $revoke)
            ->assertOk()->assertContent('');
        $this->post(route('internal-oauth.revoke'), ['client_secret' => 'incorrect'] + $revoke)->assertUnauthorized();
    }

    private function person(): User
    {
        $user = User::factory()->create(['legacy_auth_enabled' => false]);
        $this->createIndividualAccount($user);
        $credential = $user->identityCredential()->make();
        $credential->password_hash = self::PASSWORD;
        $credential->password_changed_at = now();
        $credential->save();
        return $user;
    }
}
