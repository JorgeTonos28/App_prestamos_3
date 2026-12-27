<?php

namespace Tests\Feature;

use App\Identity\CaonaIdentityClient;
use App\Models\IdentityAuditEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CaonaSessionSequenceTest extends TestCase
{
    use RefreshDatabase;

    private string $subject;
    private string $account;
    private int $profileStatus = 200;
    private int $revokeStatus = 200;
    private mixed $revokeBody = '';
    private bool $malformed = false;
    private bool $connectionFailure = false;
    private bool $revokeDuringProfile = false;
    private string $accountStatus = 'active';
    private string $accountType = 'individual';

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = (string) Str::ulid();
        $this->account = (string) Str::ulid();
        config([
            'caona.enabled' => true, 'caona.origin' => 'https://core.test',
            'caona.callback' => 'https://presto.test/auth/caona/callback',
            'caona.client_id' => '11111111-1111-4111-8111-111111111111',
            'caona.client_secret' => 'synthetic-secret', 'session.driver' => 'array',
            'session.domain' => null, 'session.http_only' => true, 'session.same_site' => 'lax',
            'tenancy.enabled' => true,
        ]);
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://core.test/oauth/token') {
                return Http::response(['access_token' => 'synthetic-access-token', 'token_type' => 'Bearer', 'expires_in' => 1800]);
            }
            if ($request->url() === 'https://core.test/api/v1/me') {
                if ($this->revokeDuringProfile) {
                    app(\App\Identity\LocalSessionRevocations::class)->revoke('synthetic-access-token', now()->addMinutes(30)->timestamp);
                }
                return Http::response($this->malformed ? ['unexpected' => true] : ['data' => [
                    'caona_user_id' => $this->subject, 'display_name' => 'Synthetic Person',
                    'email' => ['address' => 'person@example.test', 'verified' => true],
                    'account' => ['public_id' => $this->account, 'type' => $this->accountType, 'status' => $this->accountStatus],
                ]], $this->profileStatus);
            }
            if ($request->url() === 'https://core.test/oauth/revoke') {
                if ($this->connectionFailure) throw new ConnectionException('Synthetic connection failure');
                return Http::response($this->revokeBody, $this->revokeStatus);
            }
            return Http::response('', 500);
        });
    }

    private function login(): User
    {
        $user = User::forceCreate(['name' => 'Synthetic', 'email' => 'person@example.test',
            'password' => null, 'caona_user_id' => $this->subject, 'identity_linked_at' => now()]);
        $start = $this->get(route('identity.start', 'login'))->assertRedirect();
        parse_str(parse_url($start->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('identity.callback', ['state' => $query['state'], 'code' => 'synthetic-code']))
            ->assertRedirect(route('tenants.index'));
        $this->assertAuthenticatedAs($user);
        return $user;
    }

    public function test_outage_denies_then_recovers_without_destroying_a_valid_session(): void
    {
        $user = $this->login();
        $this->get(route('tenants.index'))->assertOk();
        $this->profileStatus = 503;
        $this->get(route('tenants.index'))->assertStatus(503);
        $this->assertAuthenticatedAs($user);
        $this->profileStatus = 200;
        $this->get(route('tenants.index'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_revocation_after_outage_ends_the_session_and_recovery_does_not_restore_it(): void
    {
        $this->login();
        $this->get(route('tenants.index'))->assertOk();
        $this->profileStatus = 503;
        $this->get(route('tenants.index'))->assertStatus(503);
        $this->profileStatus = 401;
        $this->getJson(route('tenants.index'))->assertUnauthorized();
        $this->assertGuest();
        $this->profileStatus = 200;
        $this->getJson(route('tenants.index'))->assertUnauthorized();
    }

    public function test_ambiguous_core_responses_deny_without_revoking_the_local_session(): void
    {
        $user = $this->login();
        foreach ([302, 400, 404, 429, 502] as $status) {
            $this->profileStatus = $status;
            $this->getJson(route('tenants.index'))->assertStatus(503);
            $this->assertAuthenticatedAs($user);
        }
        $this->profileStatus = 200;
        $this->malformed = true;
        $this->getJson(route('tenants.index'))->assertStatus(503);
        $this->malformed = false;
        $this->get(route('tenants.index'))->assertOk();
    }

    public function test_changed_core_account_denies_the_previous_session(): void
    {
        $this->login();
        $this->account = (string) Str::ulid();
        $this->getJson(route('tenants.index'))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_unknown_core_account_states_deny_without_destroying_the_session(): void
    {
        $user = $this->login();
        $this->accountStatus = 'unknown';
        $this->getJson(route('tenants.index'))->assertStatus(503);
        $this->accountStatus = 'active';
        $this->accountType = 'unknown';
        $this->getJson(route('tenants.index'))->assertStatus(503);
        $this->accountType = 'individual';
        $this->get(route('tenants.index'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_changed_core_subject_denies_the_previous_session(): void
    {
        $this->login();
        $this->subject = (string) Str::ulid();
        $this->getJson(route('tenants.index'))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_expired_token_cannot_access_even_when_core_would_accept_it(): void
    {
        $this->login();
        $this->travel(31)->minutes();
        $count = Http::recorded()->count();
        $this->getJson(route('tenants.index'))->assertUnauthorized();
        $this->assertCount($count, Http::recorded());
        $this->assertGuest();
    }

    public function test_stale_concurrent_session_cannot_return_after_logout_when_core_revocation_is_unknown(): void
    {
        $user = $this->login();
        $oldCredentials = session(CaonaIdentityClient::SESSION);
        $this->revokeStatus = 503;
        $this->post(route('logout'))->assertRedirect(route('identity.signed-out'));
        $this->assertGuest();
        // A request that loaded the old session before logout may save it afterwards.
        $this->actingAs($user)->withSession([CaonaIdentityClient::SESSION => $oldCredentials]);
        $this->getJson(route('tenants.index'))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_logout_during_core_verification_denies_the_pending_request(): void
    {
        $this->login();
        $this->revokeDuringProfile = true;
        $this->getJson(route('tenants.index'))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_only_expired_local_revocations_are_pruned(): void
    {
        $revocations = app(\App\Identity\LocalSessionRevocations::class);
        $revocations->revoke('synthetic-expired', now()->subSecond()->timestamp);
        $revocations->revoke('synthetic-active', now()->addMinute()->timestamp);
        $this->artisan('identity:prune-session-revocations')->assertSuccessful();
        $this->assertFalse($revocations->contains('synthetic-expired'));
        $this->assertTrue($revocations->contains('synthetic-active'));
    }

    public function test_revocation_migration_cannot_drop_live_denials(): void
    {
        app(\App\Identity\LocalSessionRevocations::class)->revoke('synthetic-active', now()->addMinute()->timestamp);
        $migration = require database_path('migrations/2026_12_27_000003_create_identity_session_revocations.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_membership_revocation_is_checked_on_the_next_business_request(): void
    {
        $user = $this->login();
        $tenant = Tenant::create(['name' => 'Synthetic tenant']);
        $membership = $tenant->memberships()->create(['user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
        $this->withTenant($tenant)->get(route('clients.index'))->assertOk();
        $membership->update(['status' => 'revoked']);
        $this->getJson(route('clients.index'))->assertForbidden();
        $this->assertAuthenticatedAs($user);
    }

    public static function revocations(): array
    {
        return [
            'acknowledged' => [200, '', false, 'revocation_acknowledged'],
            'rejected' => [401, '', false, 'revocation_failed'],
            'unexpected success' => [200, ['unexpected' => true], false, 'revocation_unknown'],
            'server error' => [503, '', false, 'revocation_unknown'],
            'connection lost' => [200, '', true, 'revocation_unknown'],
        ];
    }

    #[DataProvider('revocations')]
    public function test_logout_always_ends_local_session_and_records_the_actual_outcome(
        int $status, mixed $body, bool $connectionFailure, string $outcome
    ): void {
        $this->login();
        $this->revokeStatus = $status;
        $this->revokeBody = $body;
        $this->connectionFailure = $connectionFailure;
        $this->post(route('logout'))->assertRedirect(route('identity.signed-out'));
        $this->assertGuest();
        $this->assertSame($outcome, IdentityAuditEvent::where('event', 'identity.signed_out')->sole()->details['method']);
        $this->getJson(route('tenants.index'))->assertUnauthorized();
    }

    public function test_business_routes_require_identity_middleware(): void
    {
        $controllers = ['ClientController', 'LoanController', 'PaymentController', 'DashboardController',
            'SettingsController', 'SmsController', 'TenantController', 'TenantAssetController',
            'TenantInvitationController', 'ProfileController'];
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (!preg_match('/^App\\\\Http\\\\Controllers\\\\([^@]+)@/', $action, $match)
                || !in_array($match[1], $controllers, true)) continue;
            $name = $route->getName();
            if (in_array($name, ['invitations.landing', 'invitations.stage'], true)) continue;
            $this->assertContains('identity.session', $route->gatherMiddleware(), $name ?? $action);
            $checked++;
        }
        $this->assertGreaterThan(30, $checked);
    }

    public function test_federated_profile_cannot_be_changed_locally(): void
    {
        $this->login();
        $this->patchJson(route('profile.update'), ['name' => 'Changed', 'email' => 'other@example.test'])
            ->assertForbidden();
        $this->assertDatabaseHas('users', ['email' => 'person@example.test', 'name' => 'Synthetic']);
    }
}
