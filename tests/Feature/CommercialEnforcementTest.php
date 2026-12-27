<?php

namespace Tests\Feature;

use App\Commercial\CommercialAccess;
use App\Commercial\CommercialAccrualRecovery;
use App\Commercial\CommercialWriteDenied;
use App\Http\Middleware\EnsureCaonaSession;
use App\Jobs\DeliverTenantEmail;
use App\Models\Client;
use App\Models\Loan;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\LegalStatusService;
use App\Services\PaymentService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommercialEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-02-20 10:00:00');
        config(['tenancy.enabled' => true, 'commercial.enabled' => true,
            'commercial.legacy_development_writes' => true, 'commercial.status_key' => str_repeat('s', 40),
            'caona.origin' => 'https://core.test']);
        $this->withoutMiddleware(EnsureCaonaSession::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function portfolio(string $state = 'active'): array
    {
        $owner = User::factory()->create(['password' => null]);
        $owner->forceFill(['caona_user_id' => (string) Str::ulid()])->save();
        $tenant = Tenant::create(['name' => 'Synthetic portfolio']);
        TenantMembership::create(['tenant_id' => $tenant->id, 'user_id' => $owner->id, 'role' => 'owner', 'status' => 'active']);
        $account = TenantCommercialAccount::create(['tenant_id' => $tenant->id, 'owner_user_id' => $owner->id,
            'environment' => 'sandbox', 'owner_revision' => 1, 'core_owner_revision' => 1,
            'core_account_id' => (string) Str::ulid(), 'core_organization_id' => (string) Str::ulid(),
            'state' => $state, 'verified_at' => now(), 'valid_until' => now()->addSeconds(30),
            'covered_until' => in_array($state, ['active', 'canceling', 'manual'], true) ? now()->addMonth() : null]);
        $loan = app(TenantContext::class)->run($tenant->id, function () {
            $client = Client::factory()->create();
            return Loan::create(['client_id' => $client->id, 'code' => 'SYNTHETIC', 'status' => 'active',
                'start_date' => '2026-01-01', 'modality' => 'weekly', 'monthly_rate' => 5,
                'interest_mode' => 'simple', 'interest_base' => 'principal', 'days_in_month_convention' => 30,
                'installment_amount' => 100, 'principal_initial' => 1000, 'principal_outstanding' => 1000,
                'interest_accrued' => 0, 'fees_accrued' => 0, 'balance_total' => 1000,
                'enable_late_fees' => true, 'late_fee_daily_amount' => 10, 'late_fee_grace_period' => 0,
                'legal_auto_enabled' => false]);
        });
        return [$tenant, $owner, $account, $loan];
    }

    private function enforce(): void
    {
        config(['commercial.legacy_development_writes' => false]);
    }

    public function test_only_confirmed_coverage_allows_writes_and_security_blocks_reads(): void
    {
        [$a, $owner, $account, $loan] = $this->portfolio();
        [$b, $other] = $this->portfolio('expired');
        $this->enforce();
        $access = app(CommercialAccess::class);
        foreach (['active', 'canceling', 'manual'] as $state) {
            $account->update(['state' => $state]);
            $access->assertWritable($a->id);
        }
        foreach (['none', 'pending', 'checkout_uncertain', 'renewal_pending', 'past_due', 'expired', 'sync_pending', 'core_unavailable'] as $state) {
            $account->update(['state' => $state]);
            try { $access->assertWritable($a->id); $this->fail('Write should be denied.'); }
            catch (CommercialWriteDenied $error) { $this->assertSame($state, $error->reason); }
        }
        $account->update(['state' => 'blocked']);
        $this->assertSame('blocked', $access->decision($a->id));
        $account->update(['state' => 'active', 'valid_until' => now()->addSeconds(31)]);
        $this->assertSame('sync_pending', $access->decision($a->id, false));
        $account->update(['valid_until' => now()->addSeconds(10), 'covered_until' => now()->addSeconds(5)]);
        $this->assertSame('sync_pending', $access->decision($a->id, false));
        $this->assertSame('expired', $access->decision($b->id, false));
    }

    public function test_expired_portfolio_can_read_and_export_but_cannot_write_or_access_another(): void
    {
        [$a, $owner, , $loan] = $this->portfolio();
        [$b, $other, , $otherLoan] = $this->portfolio('expired');
        $this->enforce();
        $this->actingAs($other)->withSession(['tenant_id' => $b->id]);
        $this->get(route('loans.show', $otherLoan))->assertOk();
        $this->get(route('loans.legal-summary', $otherLoan))->assertOk();
        $headers = ['X-Presto-Tenant' => $b->public_id];
        $this->postJson(route('loans.payments.store', $otherLoan), ['amount' => 10, 'method' => 'cash'], $headers)->assertStatus(423);
        $this->get(route('loans.show', $loan))->assertNotFound();
        $this->postJson(route('loans.payments.store', $loan), ['amount' => 10, 'method' => 'cash'], $headers)->assertNotFound();
        $this->actingAs($owner)->withSession(['tenant_id' => $a->id]);
        $this->postJson(route('loans.payments.store', $loan), ['amount' => 10, 'method' => 'cash'],
            ['X-Presto-Tenant' => $a->public_id])->assertRedirect();
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_direct_writes_require_a_transaction_and_crossing_expiry_rolls_back(): void
    {
        [$tenant, , $account, $loan] = $this->portfolio();
        $this->enforce();
        $context = app(TenantContext::class);
        $access = app(CommercialAccess::class);
        $context->run($tenant->id, function () use ($access, $tenant, $loan) {
            try { $loan->update(['status' => 'cancelled']); $this->fail('Unscoped mutation accepted.'); }
            catch (CommercialWriteDenied $error) { $this->assertSame('transaction_required', $error->reason); }
            try {
                $access->run($tenant->id, function () use ($loan) {
                    $loan->fresh()->update(['status' => 'cancelled']);
                    Carbon::setTestNow(now()->addSeconds(31));
                });
                $this->fail('Expired transaction committed.');
            } catch (CommercialWriteDenied) {}
        });
        $context->run($tenant->id, fn () => $this->assertSame('active', $loan->fresh()->status));
    }

    public function test_remote_failure_then_recovery_never_extends_rights_and_keeps_block(): void
    {
        [$tenant, $owner, $account] = $this->portfolio();
        $this->enforce();
        $responses = [503, 'active', 'blocked', 503];
        Http::fake(function (Request $request) use (&$responses, $tenant, $owner, $account) {
            $this->assertStringEndsWith('/status-service', $request->url());
            $step = array_shift($responses);
            if ($step === 503) return Http::response([], 503);
            return Http::response(['data' => ['tenant' => $tenant->public_id, 'owner' => $owner->caona_user_id,
                'revision' => 1, 'environment' => 'sandbox', 'account_id' => $account->core_account_id,
                'organization_id' => $account->core_organization_id, 'state' => $step,
                'covered_until' => $step === 'active' ? now()->addMonth()->toIso8601String() : null,
                'verified_at' => now()->toIso8601String(), 'valid_until' => now()->addSeconds(30)->toIso8601String()]]);
        });
        $service = app(\App\Commercial\WorkspaceCommercialService::class);
        $service->refreshOperationalProjection($tenant);
        $this->assertSame('core_unavailable', $account->fresh()->state);
        $this->assertNull($account->fresh()->valid_until);
        $service->refreshOperationalProjection($tenant);
        $this->assertSame('active', $account->fresh()->state);
        $this->assertNotNull($account->fresh()->accrual_resume_requested_at);
        $service->refreshOperationalProjection($tenant);
        $service->refreshOperationalProjection($tenant);
        $this->assertSame('blocked', $account->fresh()->state);
        $this->assertNull($account->fresh()->valid_until);
    }

    public function test_recovery_matches_existing_engine_and_retries_without_duplicate_entries(): void
    {
        [$a, , $account, $loan] = $this->portfolio();
        [$b, , , $baseline] = $this->portfolio();
        $context = app(TenantContext::class);
        $payments = app(PaymentService::class);
        $legal = app(LegalStatusService::class);
        $context->run($b->id, function () use ($baseline, $payments, $legal) {
            $payments->postAccrualsThroughDueDates($baseline, now()->startOfDay());
            $legal->moveToLegalIfNeeded($baseline->fresh(), now()->startOfDay());
            $legal->ensureLegalEntryFeeExists($baseline->fresh(), now()->startOfDay());
        });
        $expected = $context->run($b->id, fn () => $baseline->fresh()->only(['balance_total', 'interest_accrued', 'fees_accrued']));
        $account->update(['accrual_suspended_at' => now()->subMonth(), 'accrual_resume_requested_at' => now()]);
        $this->enforce();
        $recovery = app(CommercialAccrualRecovery::class);
        $this->assertSame(1, $recovery->resume($a->id));
        $this->assertSame(0, $recovery->resume($a->id));
        $this->assertNotNull($account->fresh()->accrual_resumed_at);
        $context->run($a->id, function () use ($loan, $expected) {
            $actual = $loan->fresh();
            $this->assertSame($expected['balance_total'], $actual->balance_total);
            $this->assertSame($expected['interest_accrued'], $actual->interest_accrued);
            $this->assertSame($expected['fees_accrued'], $actual->fees_accrued);
            $entries = $actual->ledgerEntries()->get(['type', 'amount', 'occurred_at'])->toArray();
            $this->assertNotEmpty($entries);
        });
    }

    public function test_suspended_scheduled_tasks_and_queued_mail_do_not_write_or_send(): void
    {
        [$a, , , $loan] = $this->portfolio('expired');
        [$b, , , $active] = $this->portfolio();
        $this->enforce();
        Mail::fake();
        $this->artisan('tenants:run', ['task' => 'loans:daily-accrual'])->assertSuccessful();
        app(DeliverTenantEmail::class, ['tenantId' => $a->id, 'kind' => 'overdue', 'loanId' => $loan->id])
            ->handle(app(TenantContext::class), app(\App\Services\ArrearsCalculator::class));
        Mail::assertNothingSent();
        app(TenantContext::class)->run($a->id, fn () => $this->assertSame(0, $loan->ledgerEntries()->count()));
        app(TenantContext::class)->run($b->id, fn () => $this->assertGreaterThan(0, $active->ledgerEntries()->count()));
    }

    public function test_recovery_keeps_the_daily_scheduler_eligibility_rules(): void
    {
        [$tenant, , $account, $loan] = $this->portfolio();
        app(TenantContext::class)->run($tenant->id, fn () => $loan->update(['status' => 'under_adjustment']));
        $account->update(['accrual_resume_requested_at' => now()]);
        $this->enforce();
        $this->assertSame(0, app(CommercialAccrualRecovery::class)->resume($tenant->id));
        app(TenantContext::class)->run($tenant->id, fn () => $this->assertSame(0, $loan->ledgerEntries()->count()));
        $this->assertNull($account->fresh()->accrual_resume_requested_at);
    }
}
