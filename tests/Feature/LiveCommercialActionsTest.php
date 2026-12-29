<?php

namespace Tests\Feature;

use App\Commercial\CommercialFailure;
use App\Commercial\WorkspaceCommercialService;
use App\Identity\CaonaIdentityClient;
use App\Identity\CoreProfile;
use App\Models\CommercialCheckoutAttempt;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class LiveCommercialActionsTest extends TestCase
{
    use RefreshDatabase;

    private const ACTION_KEY = 'synthetic-action-012345678901234567890123456789';
    private const STATUS_KEY = 'synthetic-status-012345678901234567890123456789';

    private User $owner;
    private Tenant $tenant;
    private string $offer;
    private string $account;
    private string $organization;
    private string $individual;
    private string $state = 'activation_required';
    private array $actions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'tenancy.enabled' => true, 'commercial.enabled' => true, 'commercial.environment' => 'live',
            'commercial.live_status_enabled' => true, 'commercial.live_status_key' => self::STATUS_KEY,
            'commercial.live_actions_enabled' => true, 'commercial.live_action_key' => self::ACTION_KEY,
            'commercial.status_key' => str_repeat('s', 40), 'commercial.proof_key' => str_repeat('p', 40),
            'caona.enabled' => true, 'caona.origin' => 'https://core.test',
            'caona.callback' => 'https://presto.test/auth/caona/callback',
            'caona.client_id' => '11111111-1111-4111-8111-111111111111',
            'caona.client_secret' => 'synthetic-secret', 'session.driver' => 'array',
        ]);
        $this->owner = User::factory()->create(['password' => null]);
        $this->owner->forceFill(['caona_user_id' => (string) Str::ulid()])->save();
        $this->tenant = Tenant::create(['name' => 'Synthetic live portfolio']);
        TenantMembership::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id,
            'role' => 'owner', 'status' => 'active']);
        $this->offer = (string) Str::ulid();
        $this->account = (string) Str::ulid();
        $this->organization = (string) Str::ulid();
        $this->individual = (string) Str::ulid();
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://core.test/api/v1/me') {
                return Http::response(['data' => ['caona_user_id' => $this->owner->caona_user_id,
                    'display_name' => 'Synthetic owner', 'email' => ['address' => 'owner@example.test', 'verified' => true],
                    'account' => ['public_id' => $this->individual, 'type' => 'individual', 'status' => 'active']]]);
            }
            if (!str_starts_with($request->url(), 'https://core.test/api/v1/workspaces/presto/'.$this->tenant->public_id.'/live/')) {
                return Http::response([], 500);
            }
            [$encoded, $signature] = explode('.', $request->header('X-Caona-Workspace-Proof')[0]);
            $this->assertTrue(hash_equals(hash_hmac('sha256', $encoded, self::ACTION_KEY), $signature));
            $proof = json_decode(base64_decode(strtr($encoded, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($this->owner->caona_user_id, $proof['owner']);
            $this->assertSame($this->tenant->public_id, $proof['tenant']);
            $this->assertSame('live', $proof['environment']);
            $this->actions[] = $proof;
            return match ($proof['action']) {
                'catalog' => Http::response(['data' => ['environment' => 'live', 'tax_mode' => 'automatic',
                    'offers' => [['offer_id' => $this->offer, 'amount' => 3900, 'cadence' => 'monthly',
                        'months' => 1, 'discount_percent' => 0, 'tax_behavior' => 'inclusive']]]]),
                'checkout' => Http::response(['data' => ['url' => 'https://checkout.stripe.com/c/pay/synthetic']]),
                'checkout-status' => Http::response(['data' => ['state' => 'completed']]),
                'portal' => Http::response(['data' => ['url' => 'https://billing.stripe.com/p/session/synthetic']]),
                default => Http::response(['data' => [
                    'tenant' => $this->tenant->public_id, 'owner' => $this->owner->caona_user_id,
                    'revision' => 1, 'environment' => 'live', 'account_id' => $this->account,
                    'organization_id' => $this->organization, 'state' => $this->state,
                    'covered_until' => null, 'coverage_started_at' => null,
                    'operational_policy' => ['revision' => 1, 'state' => 'suspended',
                        'coverage_ended_at' => now()->subMinute()->toIso8601String(), 'grace_until' => null,
                        'suspension_at' => now()->subMinute()->toIso8601String()],
                    'verified_at' => now()->toIso8601String(), 'valid_until' => now()->addSeconds(30)->toIso8601String(),
                ]]),
            };
        });
        $profile = new CoreProfile($this->owner->caona_user_id, 'Synthetic owner', 'owner@example.test', $this->individual);
        $sealed = app(CaonaIdentityClient::class)->seal(['token' => 'synthetic-token',
            'expires_at' => now()->addMinutes(20)->timestamp], $profile);
        $this->actingAs($this->owner)->withSession([CaonaIdentityClient::SESSION => $sealed, 'tenant_id' => $this->tenant->id]);
    }

    private function headers(): array
    {
        return ['X-Presto-Tenant' => $this->tenant->public_id];
    }

    public function test_live_binding_checkout_and_return_never_grant_coverage(): void
    {
        $this->post(route('commercial.bind'), [], $this->headers())->assertRedirect();
        $this->get(route('commercial.index'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('status.state', 'activation_required')->where('catalog.environment', 'live'));
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers())
            ->assertRedirect('https://checkout.stripe.com/c/pay/synthetic');
        $this->post(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers())
            ->assertRedirect('https://checkout.stripe.com/c/pay/synthetic');
        $keys = collect($this->actions)->where('action', 'checkout')->pluck('key')->unique();
        $this->assertCount(1, $keys);
        $this->assertDatabaseCount('commercial_checkout_attempts', 1);
        $this->get(route('commercial.index'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('status.state', 'activation_required'));
        $this->assertNull(TenantCommercialAccount::sole()->covered_until);
        $this->assertSame('completed', CommercialCheckoutAttempt::sole()->state);
    }

    public function test_live_actions_require_a_separate_key_and_current_membership(): void
    {
        config(['commercial.live_action_key' => self::STATUS_KEY]);
        $this->assertFalse(\App\Commercial\CommercialEnvironment::actionsAvailable());
        try {
            app(WorkspaceCommercialService::class)->claim($this->tenant, $this->owner);
            $this->fail('Shared key accepted');
        } catch (CommercialFailure $failure) {
            $this->assertSame('commercial_disabled', $failure->reason);
        }
        config(['commercial.live_action_key' => self::ACTION_KEY]);
        $this->post(route('commercial.bind'), [], $this->headers())->assertRedirect();
        TenantMembership::where('tenant_id', $this->tenant->id)->update(['status' => 'revoked']);
        $this->postJson(route('commercial.checkout'), ['offer_id' => $this->offer], $this->headers())->assertForbidden();
        $this->postJson(route('commercial.portal'), [], $this->headers())->assertForbidden();
        $this->assertDatabaseCount('commercial_checkout_attempts', 0);
    }
}
