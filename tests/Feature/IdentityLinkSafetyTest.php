<?php

namespace Tests\Feature;

use App\Identity\CoreProfile;
use App\Identity\LocalIdentityLinker;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class IdentityLinkSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_legacy_user_and_a_core_subject_can_each_be_linked_only_once(): void
    {
        $legacy = User::factory()->create(['email' => 'legacy@example.test', 'password' => Hash::make('synthetic-password')]);
        $other = User::factory()->create(['email' => 'other@example.test', 'password' => Hash::make('synthetic-password')]);
        $tenant = Tenant::create(['name' => 'Legacy']);
        $tenant->memberships()->create(['user_id' => $legacy->id, 'role' => 'owner', 'status' => 'active']);
        $first = new CoreProfile((string) Str::ulid(), 'First', 'first@example.test', (string) Str::ulid());
        $second = new CoreProfile((string) Str::ulid(), 'Second', 'second@example.test', (string) Str::ulid());
        $linker = app(LocalIdentityLinker::class);
        $this->assertNull($linker->link($first, $legacy->email, 'wrong-password'));
        $this->assertSame($legacy->id, $linker->link($first, $legacy->email, 'synthetic-password')->id);
        $this->assertNull($linker->link($first, $other->email, 'synthetic-password'));
        $this->assertNull($linker->link($second, $legacy->email, 'synthetic-password'));
        $this->assertSame($first->id, $legacy->fresh()->caona_user_id);
        $this->assertNull($other->fresh()->caona_user_id);
        $this->assertDatabaseHas('tenant_memberships', ['tenant_id' => $tenant->id, 'user_id' => $legacy->id]);
        $this->assertDatabaseCount('identity_audit_events', 1);
    }

    public function test_expired_pending_identity_cannot_link_even_with_the_correct_password(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'caona.enabled' => true, 'caona.origin' => 'https://core.test',
            'caona.callback' => 'https://presto.test/auth/caona/callback',
            'caona.client_id' => '11111111-1111-4111-8111-111111111111', 'caona.client_secret' => 'synthetic-secret',
            'session.driver' => 'array', 'session.domain' => null, 'session.http_only' => true, 'session.same_site' => 'lax',
        ]);
        $legacy = User::factory()->create(['email' => 'legacy@example.test', 'password' => Hash::make('synthetic-password')]);
        $subject = (string) Str::ulid();
        $account = (string) Str::ulid();
        Http::fake(function (Request $request) use ($subject, $account) {
            if ($request->url() === 'https://core.test/oauth/token') return Http::response([
                'access_token' => 'synthetic-token', 'token_type' => 'Bearer', 'expires_in' => 1800,
            ]);
            return Http::response(['data' => ['caona_user_id' => $subject, 'display_name' => 'Synthetic',
                'email' => ['address' => 'core@example.test', 'verified' => true],
                'account' => ['public_id' => $account, 'type' => 'individual', 'status' => 'active']]]);
        });
        $start = $this->get(route('identity.start', 'login'))->assertRedirect();
        parse_str(parse_url($start->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('identity.callback', ['state' => $query['state'], 'code' => 'synthetic-code']))
            ->assertRedirect(route('identity.complete'));
        $this->travel(6)->minutes();
        $this->post(route('identity.link'), ['email' => $legacy->email, 'password' => 'synthetic-password', 'confirm' => true])
            ->assertRedirect(route('login'));
        $this->assertNull($legacy->fresh()->caona_user_id);
        $this->assertGuest();
        $this->assertDatabaseMissing('identity_audit_events', ['event' => 'identity.linked']);
    }

    public function test_validation_never_flashes_tokens_or_oauth_credentials(): void
    {
        config(['caona.enabled' => false]);
        $user = User::factory()->create();
        $this->actingAs($user)->from('/profile')->patch('/profile', [
            'name' => '', 'email' => '', 'password' => 'synthetic-password', 'token' => 'synthetic-invite',
            'access_token' => 'synthetic-access', 'refresh_token' => 'synthetic-refresh',
            'client_secret' => 'synthetic-secret', 'code' => 'synthetic-code', 'state' => 'synthetic-state',
            'code_verifier' => 'synthetic-verifier', 'id_token' => 'synthetic-id', 'authorization' => 'synthetic-auth',
        ])->assertSessionHasErrors(['name', 'email']);
        foreach (['password', 'token', 'access_token', 'refresh_token', 'client_secret', 'code', 'state',
            'code_verifier', 'id_token', 'authorization'] as $key) {
            $this->assertArrayNotHasKey($key, session()->getOldInput());
        }
    }
}
