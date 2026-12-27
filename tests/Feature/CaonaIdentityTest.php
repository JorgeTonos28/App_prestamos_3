<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CaonaIdentityTest extends TestCase
{
    use RefreshDatabase;

    private string $subject;
    private string $account;
    private int $profileStatus = 200;
    private int $revokeStatus = 200;
    private array $profileOverrides = [];
    private array $tokenOverrides = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = (string) Str::ulid();
        $this->account = (string) Str::ulid();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'caona.enabled' => true, 'caona.google_enabled' => true,
            'caona.origin' => 'https://core.test', 'caona.callback' => 'https://presto.test/auth/caona/callback',
            'caona.client_id' => '11111111-1111-4111-8111-111111111111', 'caona.client_secret' => 'synthetic-client-secret',
            'session.driver' => 'array', 'session.domain' => null, 'session.http_only' => true,
            'session.same_site' => 'lax', 'tenancy.enabled' => true,
        ]);
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://core.test/oauth/token') {
                return Http::response(array_merge(['access_token' => 'synthetic-access-token', 'token_type' => 'Bearer',
                    'expires_in' => 1800, 'scope' => 'read:me'], $this->tokenOverrides));
            }
            if ($request->url() === 'https://core.test/api/v1/me') {
                $data = array_replace_recursive([
                    'caona_user_id' => $this->subject, 'display_name' => 'Synthetic Person',
                    'email' => ['address' => 'core@example.test', 'verified' => true],
                    'account' => ['public_id' => $this->account, 'type' => 'individual', 'status' => 'active'],
                ], $this->profileOverrides);
                return Http::response(['data' => $data], $this->profileStatus);
            }
            if ($request->url() === 'https://core.test/oauth/revoke') return Http::response('', $this->revokeStatus);
            return Http::response('', 500);
        });
    }

    private function begin(string $intent = 'login'): array
    {
        $response = $this->get(route('identity.start', $intent))->assertRedirect();
        $url = $response->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        return $query;
    }

    private function finishCallback(array $query)
    {
        return $this->get(route('identity.callback', ['state' => $query['state'], 'code' => 'synthetic-code']));
    }

    private function linkedUser(): User
    {
        return User::forceCreate(['name' => 'Local Person', 'email' => 'local@example.test',
            'password' => null, 'caona_user_id' => $this->subject, 'identity_linked_at' => now()]);
    }

    public function test_pkce_state_and_one_time_callback(): void
    {
        $query = $this->begin('register');
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('read:me', $query['scope']);
        $this->assertSame('create', $query['prompt']);
        $this->assertSame('https://presto.test/auth/caona/callback', $query['redirect_uri']);
        $this->get(route('identity.callback', ['state' => 'wrong', 'code' => 'synthetic-code']))->assertRedirect(route('login'));
        Http::assertNothingSent();
        $this->finishCallback($query)->assertRedirect(route('identity.complete'));
        Http::assertSent(function (Request $request) use ($query) {
            if ($request->url() !== 'https://core.test/oauth/token') return false;
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=');
            return $challenge === $query['code_challenge'] && $request['redirect_uri'] === $query['redirect_uri'];
        });
        $this->finishCallback($query)->assertRedirect(route('login'));
        $this->assertCount(2, Http::recorded());
        $this->assertGuest();
    }

    public static function invalidProfiles(): array
    {
        return [
            'unverified' => [['email' => ['verified' => false]]],
            'suspended account' => [['account' => ['status' => 'suspended']]],
            'wrong account type' => [['account' => ['type' => 'organization']]],
            'malformed subject' => [['caona_user_id' => 'not-a-ulid']],
        ];
    }

    #[DataProvider('invalidProfiles')]
    public function test_invalid_core_profiles_never_start_a_local_session(array $overrides): void
    {
        $this->profileOverrides = $overrides;
        $this->finishCallback($this->begin())->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_invalid_token_response_and_expired_flow_are_rejected(): void
    {
        $this->tokenOverrides = ['scope' => 'read:me read:apps'];
        $this->finishCallback($this->begin())->assertRedirect(route('login'));
        $this->assertGuest();
        $query = $this->begin();
        $this->travel(6)->minutes();
        $this->finishCallback($query)->assertRedirect(route('login'));
        $this->assertCount(1, Http::recorded());
    }

    public function test_dual_proof_links_the_existing_id_and_preserves_history(): void
    {
        $legacy = User::factory()->create(['email' => 'legacy@example.test', 'password' => Hash::make('legacy-password')]);
        $tenant = \App\Models\Tenant::create(['name' => 'Legacy portfolio']);
        $tenant->memberships()->create(['user_id' => $legacy->id, 'role' => 'owner', 'status' => 'active']);
        app(\App\Tenancy\TenantContext::class)->run($tenant->id, function () {
            $client = \App\Models\Client::factory()->create();
            $loan = \App\Models\Loan::factory()->create(['client_id' => $client->id,
                'principal_initial' => '12345.67', 'balance_total' => '12345.67']);
            $payment = \App\Models\Payment::create(['loan_id' => $loan->id, 'client_id' => $client->id,
                'paid_at' => '2026-01-10 00:00:00', 'amount' => '12.34', 'method' => 'cash',
                'applied_principal' => '12.34', 'applied_interest' => 0, 'applied_fees' => 0]);
            $loan->ledgerEntries()->create(['payment_id' => $payment->id, 'type' => 'payment',
                'occurred_at' => '2026-01-10 00:00:00', 'amount' => '12.34', 'principal_delta' => '-12.34',
                'interest_delta' => 0, 'fees_delta' => 0, 'balance_after' => '12333.33']);
        });
        $snapshot = fn () => collect(['clients', 'loans', 'payments', 'loan_ledger_entries', 'tenant_memberships'])
            ->mapWithKeys(fn ($table) => [$table => \Illuminate\Support\Facades\DB::table($table)->orderBy('id')->get()->all()])->all();
        $before = $snapshot();
        $this->finishCallback($this->begin())->assertRedirect(route('identity.complete'));
        $this->post(route('identity.link'), ['email' => 'legacy@example.test', 'password' => 'wrong', 'confirm' => true])
            ->assertSessionHasErrors('email');
        $this->assertNull($legacy->fresh()->caona_user_id);
        $this->post(route('identity.link'), ['email' => 'legacy@example.test', 'password' => 'legacy-password', 'confirm' => true])
            ->assertRedirect(route('tenants.index'));
        $this->assertAuthenticatedAs($legacy);
        $this->assertNull($legacy->fresh()->password);
        $this->assertSame($this->subject, $legacy->fresh()->caona_user_id);
        $this->assertDatabaseHas('tenant_memberships', ['tenant_id' => $tenant->id, 'user_id' => $legacy->id, 'role' => 'owner']);
        $this->assertDatabaseHas('identity_audit_events', ['event' => 'identity.linked', 'actor_user_id' => $legacy->id]);
        $this->assertDatabaseCount('users', 1);
        $this->assertEquals($before, $snapshot());
    }

    public function test_matching_email_never_links_and_new_account_is_explicit(): void
    {
        $legacy = User::factory()->create(['email' => 'core@example.test']);
        $this->finishCallback($this->begin())->assertRedirect(route('identity.complete'));
        $this->assertGuest();
        $this->post(route('identity.create'), ['confirm' => true])->assertSessionHasErrors('confirm');
        $this->assertNull($legacy->fresh()->caona_user_id);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_new_federated_user_has_no_local_password_or_implicit_membership(): void
    {
        $this->finishCallback($this->begin())->assertRedirect(route('identity.complete'));
        $this->post(route('identity.create'), ['confirm' => true])->assertRedirect(route('tenants.index'));
        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->password);
        $this->assertSame($this->subject, $user->caona_user_id);
        $this->assertDatabaseCount('tenant_memberships', 0);
        $this->post(route('tenants.store'), ['name' => 'Unauthorized'])->assertForbidden();
    }

    public function test_identity_confirmation_and_signed_out_pages_render(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\HandleInertiaRequests::class);
        $this->finishCallback($this->begin())->assertRedirect(route('identity.complete'));
        $this->get(route('identity.complete'), ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('component', 'Identity/Complete');
        $this->get(route('identity.signed-out'), ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('component', 'Identity/SignedOut');
    }

    public function test_every_protected_request_rechecks_core_and_revocation(): void
    {
        $user = $this->linkedUser();
        $this->finishCallback($this->begin())->assertRedirect(route('tenants.index'));
        $this->get(route('tenants.index'))->assertOk();
        $this->profileStatus = 401;
        $this->get(route('tenants.index'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame($this->subject, $user->fresh()->caona_user_id);
    }

    public function test_outage_fails_closed_without_granting_stale_access(): void
    {
        $this->linkedUser();
        $this->finishCallback($this->begin());
        $this->profileStatus = 503;
        $this->get(route('tenants.index'))->assertStatus(503);
    }

    public function test_legacy_login_and_password_changes_are_disabled_in_federated_mode(): void
    {
        $user = User::factory()->create(['password' => Hash::make('legacy-password')]);
        $this->post(route('login'), ['email' => $user->email, 'password' => 'legacy-password'])->assertForbidden();
        $this->actingAs($user)->get(route('tenants.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_logout_revokes_the_token_and_clears_the_local_session(): void
    {
        $this->linkedUser();
        $this->finishCallback($this->begin());
        $this->post(route('logout'))->assertRedirect(route('identity.signed-out'));
        $this->assertGuest();
        $this->assertSame('revocation_acknowledged', \App\Models\IdentityAuditEvent::where('event', 'identity.signed_out')->sole()->details['method']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://core.test/oauth/revoke'
            && $request['token'] === 'synthetic-access-token');
    }
    public function test_logout_still_ends_the_local_session_if_core_cannot_revoke(): void
    {
        $this->linkedUser();
        $this->finishCallback($this->begin());
        $this->revokeStatus = 503;
        $this->post(route('logout'))->assertRedirect(route('identity.signed-out'));
        $this->assertGuest();
        $this->assertSame('revocation_unknown', \App\Models\IdentityAuditEvent::where('event', 'identity.signed_out')->sole()->details['method']);
    }
}
