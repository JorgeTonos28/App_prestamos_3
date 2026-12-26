<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Loan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LegalStatusService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantAccessRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_selection_changes_permissions_and_never_exposes_another_tenants_downloads(): void
    {
        config(['tenancy.enabled' => true]);
        $user = User::factory()->create();
        $a = Tenant::create(['name' => 'A']);
        $b = Tenant::create(['name' => 'B']);
        $a->memberships()->create(['user_id' => $user->id, 'role' => 'owner']);
        $b->memberships()->create(['user_id' => $user->id, 'role' => 'reader']);
        $ctx = app(TenantContext::class);
        $loanA = $ctx->run($a->id, fn () => Loan::factory()->create());
        $loanB = $ctx->run($b->id, fn () => Loan::factory()->create());

        $this->actingAs($user)->withSession(['tenant_id' => $a->id]);
        $this->get(route('loans.legal-contract', $loanB))->assertNotFound();
        $this->get(route('loans.legal-summary', $loanB))->assertNotFound();
        $this->postJson(route('loans.archive'), ['loan_ids' => [$loanB->id]])->assertUnprocessable();
        $this->post(route('tenants.select', $b->public_id))->assertRedirect(route('dashboard'));
        $this->get(route('loans.show', $loanA))->assertNotFound();
        $this->get(route('loans.legal-contract', $loanB))->assertOk();
        $this->postJson(route('loans.payments.store', $loanB), [])->assertForbidden();
    }

    public function test_reader_cannot_trigger_legal_writes_by_opening_a_loan(): void
    {
        config(['tenancy.enabled' => true]);
        $user = User::factory()->create();
        $tenant = Tenant::create(['name' => 'A']);
        $tenant->memberships()->create(['user_id' => $user->id, 'role' => 'reader']);
        $loan = app(TenantContext::class)->run($tenant->id, fn () => Loan::factory()->create([
            'status' => 'active', 'legal_auto_enabled' => true,
        ]));
        $this->mock(LegalStatusService::class)->shouldNotReceive('moveToLegalIfNeeded');
        $this->actingAs($user)->withSession(['tenant_id' => $tenant->id])
            ->get(route('loans.show', $loan))->assertOk();
    }

    public function test_account_with_membership_cannot_be_deleted(): void
    {
        config(['tenancy.enabled' => true]);
        $user = User::factory()->create();
        $tenant = Tenant::create(['name' => 'A']);
        $tenant->memberships()->create(['user_id' => $user->id, 'role' => 'owner']);
        $this->actingAs($user)->withSession(['tenant_id' => $tenant->id])
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasErrors('password');
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('tenant_memberships', ['tenant_id' => $tenant->id, 'user_id' => $user->id]);
    }

    public function test_generated_codes_do_not_reuse_soft_deleted_clients(): void
    {
        config(['tenancy.enabled' => true]);
        $tenant = Tenant::create(['name' => 'A']);
        app(TenantContext::class)->run($tenant->id, function () {
            $first = Client::factory()->create(['client_code' => '001']);
            $first->delete();
            $next = Client::factory()->create(['client_code' => null]);
            $this->assertSame('002', $next->client_code);
        });
    }
}