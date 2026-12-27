<?php

namespace Tests\Feature;

use App\Identity\CaonaIdentityClient;
use App\Identity\CoreProfile;
use App\Models\CommercialCheckoutAttempt;
use App\Models\CommercialOwnerTransfer;
use App\Models\PlatformOperator;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommercialWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private string $individual;
    private string $secret = 'synthetic-workspace-key-012345678901234567890123456789';
    private array $bindings = [];
    private array $requests = [];
    private bool $unavailable = false;
    private bool $unsafeUrl = false;
    private string $offer;
    private string $commercialState = 'none';
    private ?string $coveredUntil = null;
    private array $tokenResponses = [];
    private string $checkoutState = 'completed';
    private ?string $checkoutError = null;
    private string $transferMode = 'committed';
    private array $remoteTransfers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->individual = (string) Str::ulid();
        $this->offer = (string) Str::ulid();
        config(['tenancy.enabled' => true, 'commercial.enabled' => true, 'commercial.proof_key' => $this->secret,
            'caona.enabled' => true, 'caona.origin' => 'https://core.test',
            'caona.callback' => 'https://presto.test/auth/caona/callback',
            'caona.client_id' => '11111111-1111-4111-8111-111111111111',
            'caona.client_secret' => 'synthetic-secret', 'session.driver' => 'array',
            'session.domain' => null, 'session.http_only' => true, 'session.same_site' => 'lax']);
        $this->owner = $this->person();
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://core.test/oauth/token' && $this->tokenResponses) {
                return Http::response(array_shift($this->tokenResponses));
            }
            if ($request->url() === 'https://core.test/api/v1/me') {
                return Http::response(['data' => ['caona_user_id' => $this->owner->caona_user_id,
                    'display_name' => 'Synthetic Owner', 'email' => ['address' => 'owner@example.test', 'verified' => true],
                    'account' => ['public_id' => $this->individual, 'type' => 'individual', 'status' => 'active']]]);
            }
            if (!str_starts_with($request->url(), 'https://core.test/api/v1/workspaces/presto/')) return Http::response([], 500);
            if ($this->unavailable) return Http::response([], 503);
            $header = $request->header('X-Caona-Workspace-Proof')[0] ?? '';
            [$encoded, $signature] = array_pad(explode('.', $header), 2, '');
            if (!hash_equals(hash_hmac('sha256', $encoded, $this->secret), $signature)) return Http::response([], 403);
            $proof = json_decode(base64_decode(strtr($encoded, '-_', '+/')), true);
            $this->requests[] = $proof;
            $tenant = $proof['tenant'];
            if ($proof['action'] === 'bind') {
                $this->bindings[$tenant] ??= ['account_id' => (string) Str::ulid(), 'organization_id' => (string) Str::ulid()];
            }
            if (in_array($proof['action'], ['transfer', 'transfer-cancel', 'transfer-admin-cancel'], true)) {
                $id = $proof['transfer_id'];
                $state = $this->remoteTransfers[$id] ?? null;
                if ($state !== 'committed' && $state !== 'canceled') {
                    $state = $proof['action'] !== 'transfer' ? 'canceled'
                        : ($this->transferMode === 'lost' ? 'committed' : $this->transferMode);
                    $this->remoteTransfers[$id] = $state;
                }
                if ($this->transferMode === 'lost') {
                    $this->transferMode = 'committed';
                    return Http::response([], 503);
                }
                return Http::response(['data' => $this->bindings[$tenant] + [
                    'transfer_id' => $id, 'state' => $state, 'blocker' => $state === 'pending' ? 'checkout_unconfirmed' : null,
                    'tenant' => $tenant, 'environment' => 'sandbox', 'owner' => $state === 'committed' ? $proof['to'] : $proof['from'],
                    'revision' => $proof['revision'] + ($state === 'committed' ? 1 : 0),
                ]]);
            }
            if ($proof['action'] === 'catalog') return Http::response(['data' => [
                'environment' => 'sandbox', 'tax_mode' => 'automatic',
                'offers' => [['offer_id' => $this->offer, 'cadence' => 'monthly', 'amount' => 3900, 'months' => 1, 'discount_percent' => 0]],
            ]]);
            if ($proof['action'] === 'checkout' && $this->checkoutError) return Http::response(['error' => ['code' => $this->checkoutError]], 409);
            if ($proof['action'] === 'checkout') return Http::response(['data' => [
                'url' => $this->unsafeUrl ? 'https://evil.test/pay' : 'https://checkout.stripe.com/c/pay/synthetic',
            ]]);
            if ($proof['action'] === 'portal') return Http::response(['data' => ['url' => 'https://billing.stripe.com/p/session/synthetic']]);
            if ($proof['action'] === 'checkout-status') return Http::response(['data' => ['state' => $this->checkoutState]]);
            if (!isset($this->bindings[$tenant])) return Http::response([], 409);
            return Http::response(['data' => $this->bindings[$tenant] + ['tenant' => $tenant,
                'owner' => $proof['owner'], 'revision' => $proof['revision'], 'environment' => 'sandbox',
                'state' => $this->commercialState, 'covered_until' => $this->coveredUntil, 'cancel_at_period_end' => false,
                'coverage_started_at' => $this->coveredUntil ? now()->subDay()->toIso8601String() : null,
                'operational_policy' => ['revision' => 1, 'state' => in_array($this->commercialState, ['active','canceling','manual'], true) ? 'active' : 'none',
                    'coverage_ended_at' => null, 'grace_until' => null, 'suspension_at' => null],
                'verified_at' => now()->toIso8601String(), 'valid_until' => now()->addSeconds(30)->toIso8601String()]]);
        });
    }

    private function person(): User
    {
        $user = User::factory()->create(['password' => null]);
        $user->forceFill(['caona_user_id' => (string) Str::ulid()])->save();
        return $user;
    }

    private function tenant(User $owner): Tenant
    {
        $tenant = Tenant::create(['name' => 'Synthetic portfolio']);
        TenantMembership::create(['tenant_id' => $tenant->id, 'user_id' => $owner->id, 'role' => 'owner', 'status' => 'active']);
        return $tenant;
    }

    private function signIn(User $user, Tenant $tenant): void
    {
        $profile = new CoreProfile($user->caona_user_id, 'Synthetic Owner', 'owner@example.test', $this->individual);
        $sealed = app(CaonaIdentityClient::class)->seal(['token' => 'synthetic-access-token',
            'expires_at' => now()->addMinutes(20)->timestamp], $profile);
        $this->actingAs($user)->withSession([CaonaIdentityClient::SESSION => $sealed, 'tenant_id' => $tenant->id]);
    }

    private function headers(Tenant $tenant): array
    {
        return ['X-Presto-Tenant' => $tenant->public_id];
    }

    public function test_same_owner_binds_independent_accounts_and_return_does_not_grant_coverage(): void
    {
        $a = $this->tenant($this->owner);
        $b = $this->tenant($this->owner);
        foreach ([$a, $b] as $tenant) {
            $this->signIn($this->owner, $tenant);
            $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        }
        $accounts = TenantCommercialAccount::orderBy('tenant_id')->get();
        $this->assertCount(2, $accounts);
        $this->assertNotSame($accounts[0]->core_account_id, $accounts[1]->core_account_id);
        $this->signIn($this->owner, $a);
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers($a))
            ->assertRedirect('https://checkout.stripe.com/c/pay/synthetic');
        $this->assertDatabaseCount('commercial_checkout_attempts', 1);
        $this->get(route('commercial.index'))->assertOk();
        $this->assertSame('none', $accounts[0]->fresh()->state);
        $this->assertSame('completed', CommercialCheckoutAttempt::sole()->state);
    }

    public function test_repeated_checkout_uses_the_same_key_and_rejects_untrusted_urls(): void
    {
        $tenant = $this->tenant($this->owner);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        $this->unsafeUrl = true;
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers($tenant))->assertRedirect();
        $this->unsafeUrl = false;
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers($tenant))
            ->assertRedirect('https://checkout.stripe.com/c/pay/synthetic');
        $keys = collect($this->requests)->where('action', 'checkout')->pluck('key')->unique();
        $this->assertCount(1, $keys);
        $this->assertDatabaseCount('commercial_checkout_attempts', 1);
    }

    public function test_core_outage_invalidates_projection_and_membership_revocation_denies_access(): void
    {
        $tenant = $this->tenant($this->owner);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        $this->unavailable = true;
        $this->get(route('commercial.index'))->assertOk();
        $this->assertNull(TenantCommercialAccount::sole()->valid_until);
        $this->assertSame('core_unavailable', TenantCommercialAccount::sole()->last_error);
        TenantMembership::where('tenant_id', $tenant->id)->update(['status' => 'revoked']);
        $this->getJson(route('commercial.index'))->assertForbidden();
        $this->postJson(route('commercial.portal'), [], $this->headers($tenant))->assertForbidden();
    }

    public function test_transfer_requires_active_owner_and_preserves_core_binding(): void
    {
        $tenant = $this->tenant($this->owner);
        $next = $this->person();
        TenantMembership::create(['tenant_id' => $tenant->id, 'user_id' => $next->id, 'role' => 'owner', 'status' => 'active']);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        $original = TenantCommercialAccount::sole()->core_account_id;
        $this->transferMode = 'pending';
        $this->post(route('commercial.transfer'), ['user_id' => $next->id], $this->headers($tenant))->assertRedirect();
        $this->assertSame($this->owner->id, TenantCommercialAccount::sole()->owner_user_id);
        $this->assertSame(1, TenantCommercialAccount::sole()->owner_revision);
        $this->assertSame('pending', CommercialOwnerTransfer::sole()->state);
        $this->get(route('commercial.index'))->assertOk()->assertInertia(fn ($page) => $page->where('transfer.blocker', 'checkout_unconfirmed'));
        $this->post(route('commercial.portal'), [], $this->headers($tenant))->assertRedirect();
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers($tenant))->assertRedirect();
        $this->owner = $next;
        $this->signIn($next, $tenant);
        $this->transferMode = 'committed';
        unset($this->remoteTransfers[CommercialOwnerTransfer::sole()->id]);
        $this->post(route('commercial.reconcile'), [], $this->headers($tenant))->assertRedirect();
        $this->assertSame($original, TenantCommercialAccount::sole()->core_account_id);
        $this->assertSame(2, TenantCommercialAccount::sole()->owner_revision);
        $this->assertSame('completed', CommercialOwnerTransfer::sole()->state);
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers($tenant))
            ->assertRedirect('https://checkout.stripe.com/c/pay/synthetic');
        $this->assertDatabaseCount('commercial_checkout_attempts', 1);
    }

    public function test_lost_core_confirmation_is_recovered_without_changing_owner_twice(): void
    {
        $tenant = $this->tenant($this->owner);
        $next = $this->person();
        TenantMembership::create(['tenant_id' => $tenant->id, 'user_id' => $next->id, 'role' => 'owner', 'status' => 'active']);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        $this->transferMode = 'lost';
        $this->post(route('commercial.transfer'), ['user_id' => $next->id], $this->headers($tenant))->assertRedirect();
        $this->assertSame($this->owner->id, TenantCommercialAccount::sole()->owner_user_id);
        $this->assertSame('pending', CommercialOwnerTransfer::sole()->state);
        TenantMembership::where('tenant_id', $tenant->id)->where('user_id', $this->owner->id)->update(['status' => 'revoked']);
        $this->owner = $next;
        $this->signIn($next, $tenant);
        $this->post(route('commercial.reconcile'), [], $this->headers($tenant))->assertRedirect();
        $this->assertSame($next->id, TenantCommercialAccount::sole()->owner_user_id);
        $this->assertSame(2, TenantCommercialAccount::sole()->owner_revision);
        $this->assertSame('completed', CommercialOwnerTransfer::sole()->state);
        $this->assertCount(1, $this->remoteTransfers);
    }

    public function test_revoked_target_cancels_only_after_core_confirmation(): void
    {
        $tenant = $this->tenant($this->owner);
        $next = $this->person();
        TenantMembership::create(['tenant_id' => $tenant->id, 'user_id' => $next->id, 'role' => 'owner', 'status' => 'active']);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        $this->transferMode = 'pending';
        $this->post(route('commercial.transfer'), ['user_id' => $next->id], $this->headers($tenant))->assertRedirect();
        TenantMembership::where('tenant_id', $tenant->id)->where('user_id', $next->id)->update(['status' => 'revoked']);
        $this->post(route('commercial.reconcile'), [], $this->headers($tenant))->assertRedirect();
        $this->assertSame('canceled', CommercialOwnerTransfer::sole()->state);
        $this->assertSame($this->owner->id, TenantCommercialAccount::sole()->owner_user_id);
        $this->assertSame(1, TenantCommercialAccount::sole()->owner_revision);
    }

    public function test_orphan_recovery_requires_platform_authority_and_target_confirmation(): void
    {
        $tenant = $this->tenant($this->owner);
        $next = $this->person();
        $operator = $this->person();
        TenantMembership::create(['tenant_id' => $tenant->id, 'user_id' => $next->id, 'role' => 'owner', 'status' => 'active']);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        TenantMembership::where('tenant_id', $tenant->id)->where('user_id', $this->owner->id)->update(['status' => 'revoked']);
        $args = ['tenant' => $tenant->public_id, 'operator' => $operator->caona_user_id,
            'target' => $next->caona_user_id, 'reference' => 'TEST-RECOVERY'];
        $this->artisan('platform:recover-commercial-owner', $args + ['--apply' => true])->assertFailed();
        PlatformOperator::create(['user_id' => $operator->id, 'active' => true, 'authorization_ref' => 'TEST-OP']);
        $this->artisan('platform:recover-commercial-owner', $args)->assertSuccessful();
        $this->assertDatabaseCount('commercial_owner_transfers', 0);
        $this->artisan('platform:recover-commercial-owner', $args + ['--apply' => true])->assertSuccessful();
        $this->assertSame($this->owner->id, TenantCommercialAccount::sole()->owner_user_id);
        $this->owner = $next;
        $this->signIn($next, $tenant);
        $this->post(route('commercial.reconcile'), [], $this->headers($tenant))->assertRedirect();
        $this->assertSame($next->id, TenantCommercialAccount::sole()->owner_user_id);
        $this->assertSame('completed', CommercialOwnerTransfer::sole()->state);
    }

    public function test_platform_operator_can_reconcile_only_when_both_participants_are_revoked(): void
    {
        $tenant = $this->tenant($this->owner);
        $next = $this->person();
        $operator = $this->person();
        PlatformOperator::create(['user_id' => $operator->id, 'active' => true, 'authorization_ref' => 'TEST-OP']);
        TenantMembership::create(['tenant_id' => $tenant->id, 'user_id' => $next->id, 'role' => 'owner', 'status' => 'active']);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        $this->transferMode = 'pending';
        $this->post(route('commercial.transfer'), ['user_id' => $next->id], $this->headers($tenant))->assertRedirect();
        $this->owner = $operator;
        $this->signIn($operator, $tenant);
        $this->post(route('platform.commercial.reconcile', $tenant->public_id), ['reference' => 'TEST-REVIEW'])->assertRedirect();
        $this->assertSame('pending', CommercialOwnerTransfer::sole()->state);
        TenantMembership::where('tenant_id', $tenant->id)->update(['status' => 'revoked']);
        $this->post(route('platform.commercial.reconcile', $tenant->public_id), ['reference' => 'TEST-REVIEW'])->assertRedirect();
        $this->assertSame('canceled', CommercialOwnerTransfer::sole()->state);
        $this->assertSame(1, TenantCommercialAccount::sole()->owner_revision);
        $this->assertDatabaseHas('commercial_events', ['event' => 'owner.transfer_admin_reconciled', 'actor_user_id' => $operator->id]);
        $this->getJson(route('loans.index'))->assertForbidden();
    }

    public function test_platform_operator_has_no_implicit_financial_access(): void
    {
        $tenant = $this->tenant($this->owner);
        $this->signIn($this->owner, $tenant);
        $this->get(route('platform.commercial'))->assertForbidden();
        $operator = $this->person();
        PlatformOperator::create(['user_id' => $operator->id, 'active' => true, 'authorization_ref' => 'TEST-123']);
        $this->owner = $operator;
        $this->signIn($operator, $tenant);
        $queries = [];
        DB::listen(function ($query) use (&$queries) { $queries[] = strtolower($query->sql); });
        $this->get(route('platform.commercial'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('accounts.data.0.state', 'unlinked'));
        $this->assertFalse(collect($queries)->contains(fn ($sql) => preg_match('/\b(loans|clients|payments|loan_ledger_entries)\b/', $sql)));
        $this->getJson(route('loans.index'))->assertForbidden();
    }

    public function test_projection_never_outlives_coverage_and_fails_closed_on_outage(): void
    {
        $tenant = $this->tenant($this->owner);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        $this->commercialState = 'active';
        $this->coveredUntil = now()->addSeconds(10)->toIso8601String();
        $this->get(route('commercial.index'))->assertOk();
        $account = TenantCommercialAccount::sole();
        $this->assertSame('active', $account->state);
        $this->assertTrue($account->valid_until->lessThanOrEqualTo($account->covered_until));
        $this->unavailable = true;
        $this->get(route('commercial.index'))->assertOk();
        $this->assertSame('core_unavailable', $account->fresh()->state);
        $this->assertNull($account->fresh()->valid_until);
    }

    public function test_commercial_oauth_requires_the_complete_scope_set(): void
    {
        $identity = app(CaonaIdentityClient::class);
        parse_str(parse_url($identity->authorizationUrl('synthetic-state', 'synthetic-verifier', 'login'), PHP_URL_QUERY), $query);
        $this->assertSame('read:me billing:read billing:write billing:portal', $query['scope']);
        $this->tokenResponses = [
            ['access_token' => 'synthetic', 'token_type' => 'Bearer', 'expires_in' => 1800],
            ['access_token' => 'synthetic', 'token_type' => 'Bearer', 'expires_in' => 1800, 'scope' => 'read:me'],
        ];
        $this->assertSame('synthetic', $identity->exchange('code', 'verifier')['token']);
        $this->expectException(\App\Identity\IdentityFailure::class);
        $identity->exchange('code', 'verifier');
    }

    public function test_abandoned_checkout_can_be_replaced_only_after_core_confirms_expiry(): void
    {
        $tenant = $this->tenant($this->owner);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers($tenant))->assertRedirect();
        $first = CommercialCheckoutAttempt::sole();
        $this->checkoutState = 'uncertain';
        $this->get(route('commercial.index'))->assertOk();
        $this->post(route('commercial.checkout'), ['offer_id' => (string) Str::ulid()], $this->headers($tenant))->assertRedirect();
        $this->assertDatabaseCount('commercial_checkout_attempts', 1);
        $this->checkoutState = 'expired';
        $this->get(route('commercial.index'))->assertOk();
        $this->assertSame('expired', $first->fresh()->state);
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers($tenant))->assertRedirect();
        $this->assertDatabaseCount('commercial_checkout_attempts', 2);
    }

    public function test_short_manual_coverage_rejection_is_definitive_and_grants_nothing(): void
    {
        $tenant = $this->tenant($this->owner);
        $this->signIn($this->owner, $tenant);
        $this->post(route('commercial.bind'), [], $this->headers($tenant))->assertRedirect();
        $this->commercialState = 'manual';
        $this->coveredUntil = now()->addHours(47)->toIso8601String();
        $this->get(route('commercial.index'))->assertOk();
        $this->checkoutError = 'coverage_too_close';
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers($tenant))
            ->assertRedirect()->assertSessionHas('error');
        $this->assertSame('failed', CommercialCheckoutAttempt::sole()->state);
        $this->assertSame('sync_pending', TenantCommercialAccount::sole()->state);
        $this->assertNull(TenantCommercialAccount::sole()->valid_until);
        $this->get(route('commercial.index'))->assertOk();
        $this->assertSame('manual', TenantCommercialAccount::sole()->state);
        $this->checkoutError = null;
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers($tenant))
            ->assertRedirect('https://checkout.stripe.com/c/pay/synthetic');
        $this->assertDatabaseCount('commercial_checkout_attempts', 2);
    }
}
