<?php

namespace Tests\Feature;

use App\Identity\CaonaIdentityClient;
use App\Identity\TenantInvitations;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TenantInvitationIdentityTest extends TestCase
{
    use RefreshDatabase;

    private array $profiles = [];
    private User $owner;
    private User $recipient;
    private Tenant $tenant;
    private Tenant $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'caona.enabled' => true, 'caona.origin' => 'https://core.test',
            'caona.callback' => 'https://presto.test/auth/caona/callback',
            'caona.client_id' => '11111111-1111-4111-8111-111111111111', 'caona.client_secret' => 'synthetic-secret',
            'session.driver' => 'array', 'session.domain' => null, 'session.http_only' => true,
            'session.same_site' => 'lax', 'tenancy.enabled' => true, 'tenancy.local_provisioning' => true,
        ]);
        $this->owner = $this->person('owner');
        $this->recipient = $this->person('recipient');
        $this->tenant = Tenant::create(['name' => 'A']);
        $this->other = Tenant::create(['name' => 'B']);
        $this->tenant->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner', 'status' => 'active']);
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://core.test/api/v1/me') {
                $token = str_replace('Bearer ', '', $request->header('Authorization')[0] ?? '');
                $profile = $this->profiles[$token] ?? null;
                return $profile ? Http::response(['data' => $profile]) : Http::response([], 401);
            }
            if ($request->url() === 'https://core.test/oauth/token') {
                return Http::response(['access_token' => 'synthetic-'.$this->recipient->caona_user_id,
                    'token_type' => 'Bearer', 'expires_in' => 1800]);
            }
            return Http::response([], 500);
        });
    }

    private function person(string $name): User
    {
        $subject = (string) Str::ulid();
        $user = User::forceCreate(['name' => $name, 'email' => $name.'-local@example.test', 'password' => null,
            'caona_user_id' => $subject, 'identity_linked_at' => now()]);
        $this->profiles['synthetic-'.$subject] = [
            'caona_user_id' => $subject, 'display_name' => $name,
            'email' => ['address' => $name.'@example.test', 'verified' => true],
            'account' => ['public_id' => (string) Str::ulid(), 'type' => 'individual', 'status' => 'active'],
        ];
        return $user;
    }

    private function asIdentity(User $user): void
    {
        $token = 'synthetic-'.$user->caona_user_id;
        $profile = \App\Identity\CoreProfile::fromResponse(['data' => $this->profiles[$token]]);
        $sealed = app(CaonaIdentityClient::class)->seal(['token' => $token,
            'expires_at' => now()->addMinutes(30)->timestamp], $profile);
        $this->actingAs($user)->withSession([CaonaIdentityClient::SESSION => $sealed]);
    }

    private function invitation(string $email = 'recipient@example.test', string $role = 'operator'): string
    {
        return app(TenantInvitations::class)->create($this->tenant->id, $this->owner->id, $email, $role);
    }

    private function stage(string $token): void
    {
        $this->post(route('invitations.stage'), ['token' => $token])->assertRedirect();
    }

    public function test_owner_creates_a_single_use_secret_and_cannot_revoke_another_tenant(): void
    {
        $this->asIdentity($this->owner);
        $this->withTenant($this->tenant)->postJson(route('invitations.store'), [
            'email' => 'Recipient@example.test', 'role' => 'operator',
        ])->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $invitation = TenantInvitation::sole();
        $this->assertSame('recipient@example.test', $invitation->email);
        $this->assertDatabaseHas('identity_audit_events', ['event' => 'invitation.created', 'invitation_id' => $invitation->id]);
        $this->postJson(route('invitations.store'), ['email' => 'recipient@example.test', 'role' => 'reader'])->assertStatus(409);
        $otherOwner = $this->person('otherowner');
        $this->other->memberships()->create(['user_id' => $otherOwner->id, 'role' => 'owner', 'status' => 'active']);
        app(TenantInvitations::class)->create($this->other->id, $otherOwner->id, 'someone@example.test', 'reader');
        $foreign = TenantInvitation::where('tenant_id', $this->other->id)->firstOrFail();
        $this->deleteJson(route('invitations.revoke', $foreign->id))->assertNotFound();
        $this->assertSame('pending', $foreign->fresh()->status);
    }

    public function test_acceptance_requires_the_verified_core_email_and_consumes_the_token(): void
    {
        $token = $this->invitation();
        $this->asIdentity($this->recipient);
        $this->stage($token);
        $this->get(route('invitations.review'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('invitation.tenant', 'A'));
        $this->assertDatabaseMissing('tenant_memberships', ['tenant_id' => $this->tenant->id, 'user_id' => $this->recipient->id]);
        $this->post(route('invitations.respond'), ['action' => 'accept'])->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('tenant_memberships', ['tenant_id' => $this->tenant->id, 'user_id' => $this->recipient->id, 'role' => 'operator']);
        $this->assertDatabaseHas('tenant_invitations', ['status' => 'accepted', 'accepted_by' => $this->recipient->id]);
        $this->assertDatabaseHas('identity_audit_events', ['event' => 'invitation.accepted', 'actor_user_id' => $this->recipient->id]);
        $this->stage($token);
        $this->get(route('invitations.review'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('invitation', null));
        $this->post(route('invitations.respond'), ['action' => 'accept'])->assertRedirect(route('invitations.review'));
        $this->assertDatabaseCount('tenant_memberships', 2);
    }

    public function test_token_does_not_grant_access_to_another_verified_identity(): void
    {
        $token = $this->invitation();
        $intruder = $this->person('intruder');
        $this->asIdentity($intruder);
        $this->stage($token);
        $this->get(route('invitations.review'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('invitation', null));
        $this->post(route('invitations.respond'), ['action' => 'accept']);
        $this->assertDatabaseMissing('tenant_memberships', ['user_id' => $intruder->id]);
        $this->assertDatabaseHas('tenant_invitations', ['status' => 'pending']);
    }

    public function test_rejection_revocation_and_expiration_are_audited_once(): void
    {
        $token = $this->invitation();
        $this->asIdentity($this->recipient);
        $this->stage($token);
        $this->post(route('invitations.respond'), ['action' => 'reject'])->assertRedirect(route('tenants.index'));
        $this->assertDatabaseHas('identity_audit_events', ['event' => 'invitation.rejected']);
        $second = $this->invitation();
        $invitation = TenantInvitation::where('token_hash', hash('sha256', $second))->firstOrFail();
        $invitation->update(['expires_at' => now()->subSecond()]);
        $this->stage($second);
        $this->get(route('invitations.review'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('invitation', null));
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->artisan('invitations:expire')->assertSuccessful();
        $this->artisan('invitations:expire')->assertSuccessful();
        $this->assertSame('expired', $invitation->fresh()->status);
        $this->assertDatabaseCount('identity_audit_events', 4);
        $third = $this->invitation();
        $this->assertTrue(app(TenantInvitations::class)->revoke($this->tenant->id, $this->owner->id,
            TenantInvitation::where('token_hash', hash('sha256', $third))->value('id')));
        $this->stage($third);
        $this->get(route('invitations.review'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('invitation', null));
        $this->assertDatabaseHas('identity_audit_events', ['event' => 'invitation.revoked']);
    }

    public function test_revocation_blocks_an_old_invitation_and_an_active_session(): void
    {
        $this->tenant->memberships()->create(['user_id' => $this->recipient->id, 'role' => 'operator', 'status' => 'active']);
        $token = $this->invitation();
        $this->travel(2)->seconds();
        $this->asIdentity($this->owner);
        $this->withTenant($this->tenant)->putJson(route('tenants.members.update', $this->recipient->id),
            ['role' => 'operator', 'status' => 'revoked'])->assertNoContent();
        $this->asIdentity($this->recipient);
        $this->getJson(route('clients.index'))->assertForbidden();
        $this->stage($token);
        $this->post(route('invitations.respond'), ['action' => 'accept']);
        $this->assertDatabaseHas('tenant_memberships', ['tenant_id' => $this->tenant->id,
            'user_id' => $this->recipient->id, 'status' => 'revoked']);
        $this->assertDatabaseHas('identity_audit_events', ['event' => 'membership.updated', 'actor_user_id' => $this->owner->id]);
    }

    public function test_only_a_new_invitation_can_restore_a_revoked_membership(): void
    {
        $this->tenant->memberships()->create(['user_id' => $this->recipient->id, 'role' => 'operator', 'status' => 'active']);
        $old = $this->invitation();
        $this->travel(2)->seconds();
        $this->asIdentity($this->owner);
        $this->withTenant($this->tenant)->putJson(route('tenants.members.update', $this->recipient->id),
            ['role' => 'operator', 'status' => 'revoked'])->assertNoContent();
        $this->travel(2)->seconds();
        $oldId = TenantInvitation::where('token_hash', hash('sha256', $old))->value('id');
        app(TenantInvitations::class)->revoke($this->tenant->id, $this->owner->id, $oldId);
        $new = $this->invitation('recipient@example.test', 'reader');
        $this->asIdentity($this->recipient);
        $this->stage($new);
        $this->post(route('invitations.respond'), ['action' => 'accept'])->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('tenant_memberships', ['tenant_id' => $this->tenant->id,
            'user_id' => $this->recipient->id, 'role' => 'reader', 'status' => 'active']);
    }

    public function test_owner_cannot_be_removed_and_public_portfolio_creation_stays_disabled(): void
    {
        $this->asIdentity($this->owner);
        $this->withTenant($this->tenant)->putJson(route('tenants.members.update', $this->owner->id),
            ['role' => 'reader', 'status' => 'revoked'])->assertStatus(422);
        $this->postJson(route('tenants.store'), ['name' => 'Unapproved'])->assertForbidden();
        $this->assertDatabaseHas('tenant_memberships', ['tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id, 'role' => 'owner', 'status' => 'active']);
    }

    public function test_non_owner_cannot_invite_or_reactivate_a_revoked_member(): void
    {
        $this->tenant->memberships()->create(['user_id' => $this->recipient->id, 'role' => 'admin', 'status' => 'active']);
        $this->asIdentity($this->recipient);
        $this->withTenant($this->tenant)->postJson(route('invitations.store'),
            ['email' => 'someone@example.test', 'role' => 'reader'])->assertForbidden();
        $this->tenant->memberships()->where('user_id', $this->recipient->id)->update(['status' => 'revoked']);
        $this->asIdentity($this->owner);
        $this->putJson(route('tenants.members.update', $this->recipient->id), ['role' => 'admin', 'status' => 'active'])->assertForbidden();
    }

    public function test_invitation_survives_real_oauth_callback_without_creating_a_second_user(): void
    {
        $token = $this->invitation();
        $this->stage($token);
        $start = $this->get(route('identity.start', 'login'))->assertRedirect();
        parse_str(parse_url($start->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('identity.callback', ['state' => $query['state'], 'code' => 'synthetic-code']))
            ->assertRedirect(route('invitations.review'));
        $this->assertAuthenticatedAs($this->recipient);
        $this->get(route('invitations.review'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('invitation.tenant', 'A'));
        $this->post(route('invitations.respond'), ['action' => 'accept'])->assertRedirect(route('dashboard'));
        $this->assertDatabaseCount('users', 2);
    }

    public function test_a_verified_email_change_between_review_and_acceptance_denies_the_invitation(): void
    {
        $token = $this->invitation();
        $this->asIdentity($this->recipient);
        $this->stage($token);
        $this->get(route('invitations.review'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('invitation.tenant', 'A'));
        $key = 'synthetic-'.$this->recipient->caona_user_id;
        $this->profiles[$key]['email']['address'] = 'changed@example.test';
        $this->post(route('invitations.respond'), ['action' => 'accept'])->assertRedirect(route('invitations.review'));
        $this->assertDatabaseMissing('tenant_memberships', ['user_id' => $this->recipient->id]);
        $this->assertDatabaseHas('tenant_invitations', ['status' => 'pending']);
        $this->assertDatabaseMissing('identity_audit_events', ['event' => 'invitation.accepted']);
    }

    public function test_two_sessions_cannot_consume_the_same_invitation_twice(): void
    {
        $token = $this->invitation();
        $profile = \App\Identity\CoreProfile::fromResponse(['data' => $this->profiles['synthetic-'.$this->recipient->caona_user_id]]);
        $invitations = app(TenantInvitations::class);
        $this->assertNotNull($invitations->review($token, $profile));
        $this->assertNotNull($invitations->review($token, $profile));
        $this->assertSame($this->tenant->id, $invitations->respond($token, $profile, $this->recipient->id, true));
        $this->assertNull($invitations->respond($token, $profile, $this->recipient->id, true));
        $this->assertDatabaseCount('tenant_memberships', 2);
        $this->assertSame(1, \App\Models\IdentityAuditEvent::where('event', 'invitation.accepted')->count());
    }

    public function test_invitation_secrets_are_not_put_in_redirects_or_audit_details(): void
    {
        $token = $this->invitation();
        $this->asIdentity($this->recipient);
        $response = $this->post(route('invitations.stage'), ['token' => $token])->assertRedirect();
        $this->assertStringNotContainsString($token, $response->headers->get('Location'));
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $this->post(route('invitations.respond'), ['action' => 'accept'])->assertRedirect();
        $events = \App\Models\IdentityAuditEvent::all()->toJson();
        $this->assertStringNotContainsString($token, $events);
        $this->assertStringNotContainsString('synthetic-'.$this->recipient->caona_user_id, $events);

        app(\App\Identity\IdentityAudit::class)->record('test.sanitized', details: [
            'role' => $token, 'method' => $token, 'status' => $token, 'token' => $token,
        ]);
        $this->assertNull(\App\Models\IdentityAuditEvent::where('event', 'test.sanitized')->sole()->details);
    }

    public function test_invitation_tokens_in_query_strings_are_rejected(): void
    {
        $token = $this->invitation();
        $this->post(route('invitations.stage', ['token' => $token]))->assertNotFound();
        $this->assertFalse(session()->has('caona.invitation'));
        $this->postJson(route('invitations.stage'), ['token' => $token])->assertRedirect();
        $this->assertTrue(session()->has('caona.invitation'));
    }
}
