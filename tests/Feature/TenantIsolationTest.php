<?php
namespace Tests\Feature;
use App\Models\Client;
use App\Models\Loan;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_membership_controls_selection_and_resource_access(): void
    {
        config(['tenancy.enabled' => true]);
        $user = User::factory()->create();
        $a = Tenant::create(['name' => 'A']);
        $b = Tenant::create(['name' => 'B']);
        $a->memberships()->create(['user_id' => $user->id, 'role' => 'owner']);
        $context = app(TenantContext::class);
        $clientA = $context->run($a->id, fn () => Client::factory()->create(['client_code' => '001']));
        $clientB = $context->run($b->id, fn () => Client::factory()->create(['client_code' => '001']));
        $loanA = $context->run($a->id, fn () => Loan::factory()->create(['client_id' => $clientA->id, 'code' => 'SAME']));
        $loanB = $context->run($b->id, fn () => Loan::factory()->create(['client_id' => $clientB->id, 'code' => 'SAME']));
        $this->assertSame(0, Client::count());
        $this->actingAs($user)->withSession(['tenant_id' => $a->id]);
        $this->get(route('clients.show', $clientA))->assertOk();
        $this->get(route('clients.show', $clientB))->assertNotFound();
        $this->get(route('loans.show', $loanB))->assertNotFound();
        $this->post(route('loans.payments.store', $loanB), [])->assertNotFound();
        $this->post(route('tenants.select', $b->public_id))->assertNotFound();
        $this->assertSame($a->id, $context->run($a->id, fn () => $loanA->fresh()->tenant_id));
    }

    public function test_cross_tenant_relationships_are_rejected(): void
    {
        config(['tenancy.enabled' => true]);
        $a = Tenant::create(['name' => 'A']);
        $b = Tenant::create(['name' => 'B']);
        $ctx = app(TenantContext::class);
        $client = $ctx->run($b->id, fn () => Client::factory()->create());
        $this->expectException(LogicException::class);
        $ctx->run($a->id, fn () => Loan::factory()->create(['client_id' => $client->id]));
    }

    public function test_last_owner_cannot_be_revoked(): void
    {
        config(['tenancy.enabled' => true]);
        $user = User::factory()->create();
        $a = Tenant::create(['name' => 'A']);
        $a->memberships()->create(['user_id' => $user->id, 'role' => 'owner']);
        $this->actingAs($user)->withSession(['tenant_id' => $a->id])
            ->put(route('tenants.members.update', $user->id), ['role' => 'reader', 'status' => 'revoked'])->assertStatus(422);
    }
}
