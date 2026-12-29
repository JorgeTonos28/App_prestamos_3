<?php

namespace Tests\Feature;

use App\Commercial\CommercialAccess;
use App\Commercial\CommercialFailure;
use App\Commercial\CommercialStatusClient;
use App\Commercial\WorkspaceCommercialService;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class LiveCommercialStatusTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $owner;
    private TenantCommercialAccount $account;
    private array $response = [];
    private int $httpStatus = 200;
    private const LIVE_KEY = 'synthetic-live-only-012345678901234567890123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial.enabled' => true, 'commercial.legacy_development_writes' => false, 'commercial.environment' => 'live',
            'commercial.live_status_enabled' => true, 'commercial.live_status_key' => self::LIVE_KEY,
            'commercial.status_key' => str_repeat('s', 40), 'commercial.proof_key' => str_repeat('p', 40),
            'caona.origin' => 'https://core.test']);
        $this->owner = User::factory()->create(['password' => null]);
        $this->owner->forceFill(['caona_user_id' => (string) Str::ulid()])->save();
        $this->tenant = Tenant::create(['name' => 'Synthetic live contract']);
        TenantMembership::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id,
            'role' => 'owner', 'status' => 'active']);
        $this->account = TenantCommercialAccount::create(['tenant_id' => $this->tenant->id,
            'owner_user_id' => $this->owner->id, 'environment' => 'live', 'owner_revision' => 1,
            'core_owner_revision' => 1, 'core_account_id' => (string) Str::ulid(),
            'core_organization_id' => (string) Str::ulid(), 'state' => 'unknown']);
        $this->response = ['tenant' => $this->tenant->public_id, 'owner' => $this->owner->caona_user_id,
            'revision' => 1, 'environment' => 'live', 'account_id' => $this->account->core_account_id,
            'organization_id' => $this->account->core_organization_id, 'state' => 'exception',
            'covered_until' => now()->addDay()->toIso8601String(), 'coverage_started_at' => now()->subDay()->toIso8601String(),
            'operational_policy' => ['revision' => 1, 'state' => 'active', 'coverage_ended_at' => null,
                'grace_until' => null, 'suspension_at' => null]];
        Http::fake(function (Request $request) {
            $this->assertSame('https://core.test/api/v1/workspaces/presto/'.$this->tenant->public_id.'/live/status-service', $request->url());
            [$proof, $signature] = explode('.', $request->header('X-Caona-Workspace-Status')[0]);
            $this->assertTrue(hash_equals(hash_hmac('sha256', $proof, self::LIVE_KEY), $signature));
            $claims = json_decode(base64_decode(strtr($proof, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('live', $claims['environment']);
            $this->assertSame($this->tenant->public_id, $claims['tenant']);
            $this->assertSame('workspaces:status:read', $claims['scope']);
            return Http::response(['data' => $this->response + ['verified_at' => now()->toIso8601String(),
                'valid_until' => now()->addSeconds(30)->toIso8601String()]], $this->httpStatus);
        });
    }

    public function test_exception_is_bounded_and_activation_requirement_freezes_at_core_cutoff(): void
    {
        $service = app(WorkspaceCommercialService::class);
        $access = app(CommercialAccess::class);
        $service->refreshOperationalProjection($this->tenant);
        $this->assertSame('active', $access->decision($this->tenant->id));
        $this->assertTrue($this->account->fresh()->valid_until->lessThanOrEqualTo(now()->addSeconds(30)));
        $this->response['state'] = 'activation_required';
        $this->response['covered_until'] = null;
        $this->response['coverage_started_at'] = null;
        $cutoff = now()->toIso8601String();
        $this->response['operational_policy'] = ['revision' => 1, 'state' => 'suspended',
            'coverage_ended_at' => $cutoff, 'grace_until' => null, 'suspension_at' => $cutoff];
        $service->refreshOperationalProjection($this->tenant);
        $this->assertSame('suspended', $access->decision($this->tenant->id));
        $this->assertSame($cutoff, $this->account->fresh()->accrual_suspended_at->toIso8601String());
    }

    public function test_confirmed_subscription_requires_recovery_after_exception_ends(): void
    {
        $service = app(WorkspaceCommercialService::class);
        $access = app(CommercialAccess::class);
        $service->refreshOperationalProjection($this->tenant);
        $this->travel(1)->seconds();
        $cutoff = now()->toIso8601String();
        $this->response['state'] = 'activation_required';
        $this->response['covered_until'] = null;
        $this->response['coverage_started_at'] = null;
        $this->response['operational_policy'] = ['revision' => 1, 'state' => 'suspended',
            'coverage_ended_at' => $cutoff, 'grace_until' => null, 'suspension_at' => $cutoff];
        $service->refreshOperationalProjection($this->tenant);
        $this->assertSame('suspended', $access->decision($this->tenant->id, false));
        $this->assertNull($this->account->fresh()->covered_until);

        $this->travel(1)->seconds();
        $this->response['state'] = 'active';
        $this->response['covered_until'] = now()->addMonth()->toIso8601String();
        $this->response['coverage_started_at'] = now()->toIso8601String();
        $this->response['operational_policy'] = ['revision' => 1, 'state' => 'active',
            'coverage_ended_at' => null, 'grace_until' => null, 'suspension_at' => null];
        $service->refreshOperationalProjection($this->tenant);
        $this->assertSame('reactivating', $access->decision($this->tenant->id, false));
        app(\App\Commercial\CommercialAccrualRecovery::class)->resume($this->tenant->id);
        $this->assertSame('active', $access->decision($this->tenant->id, false));
        $this->assertNotNull($this->account->fresh()->reconciliation_required_at);
        $this->assertNull($this->account->fresh()->reconciliation_confirmed_at);
    }
    public function test_wrong_environment_or_outage_cannot_keep_a_positive_projection(): void
    {
        $service = app(WorkspaceCommercialService::class);
        $access = app(CommercialAccess::class);
        $service->refreshOperationalProjection($this->tenant);
        $this->response['environment'] = 'sandbox';
        $service->refreshOperationalProjection($this->tenant);
        $this->assertSame('sync_pending', $access->decision($this->tenant->id, false));
        $this->assertNull($this->account->fresh()->valid_until);
        $this->httpStatus = 503;
        $service->refreshOperationalProjection($this->tenant);
        $this->assertSame('core_unavailable', $access->decision($this->tenant->id, false));
    }

    public function test_live_requires_a_separate_key_and_does_not_allow_local_checkout_or_binding(): void
    {
        config(['commercial.live_status_key' => config('commercial.status_key')]);
        $this->assertSame('sync_pending', app(CommercialAccess::class)->decision($this->tenant->id));
        try {
            app(CommercialStatusClient::class)->status($this->tenant->public_id, 'live');
            $this->fail('Shared key accepted');
        } catch (CommercialFailure) {}
        config(['commercial.live_status_key' => self::LIVE_KEY]);
        $this->expectException(CommercialFailure::class);
        app(WorkspaceCommercialService::class)->claim($this->tenant, $this->owner);
    }

    public function test_membership_revocation_overrides_cached_exception(): void
    {
        app(WorkspaceCommercialService::class)->refreshOperationalProjection($this->tenant);
        TenantMembership::where('tenant_id', $this->tenant->id)->update(['status' => 'revoked']);
        $this->assertSame('sync_pending', app(CommercialAccess::class)->decision($this->tenant->id, false));
    }
}