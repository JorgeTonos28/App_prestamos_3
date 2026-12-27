<?php

namespace Tests\Feature;

use App\Commercial\CommercialAccess;
use App\Commercial\CommercialAccrualRecovery;
use App\Commercial\CommercialWriteDenied;
use App\Commercial\WorkspaceCommercialService;
use App\Http\Middleware\EnsureCaonaSession;
use App\Jobs\DeliverTenantEmail;
use App\Models\Client;
use App\Models\Loan;
use App\Models\Tenant;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\ArrearsCalculator;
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

    private array $remote = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-02-20 10:00:00');
        config(['tenancy.enabled' => true, 'commercial.enabled' => true,
            'commercial.legacy_development_writes' => true, 'commercial.status_key' => str_repeat('s', 40),
            'caona.origin' => 'https://core.test', 'commercial.archive_days' => 90]);
        $this->withoutMiddleware(EnsureCaonaSession::class);
        Http::fake(function (Request $request) {
            if (!preg_match('~/workspaces/presto/([^/]+)/sandbox/status-service$~', $request->url(), $m)) return Http::response([], 503);
            $data = $this->remote[$m[1]] ?? null;
            if (!$data) return Http::response([], 503);
            return Http::response(['data' => $data + ['verified_at' => now()->toIso8601String(),
                'valid_until' => now()->addSeconds(30)->toIso8601String()]]);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function portfolio(string $code = 'TEST'): array
    {
        config(['commercial.legacy_development_writes' => true]);
        $owner = User::factory()->create(['password' => null]);
        $owner->forceFill(['caona_user_id' => (string) Str::ulid()])->save();
        $tenant = Tenant::create(['name' => 'Synthetic '.$code]);
        TenantMembership::create(['tenant_id' => $tenant->id, 'user_id' => $owner->id, 'role' => 'owner', 'status' => 'active']);
        $account = TenantCommercialAccount::create(['tenant_id' => $tenant->id, 'owner_user_id' => $owner->id,
            'environment' => 'sandbox', 'owner_revision' => 1, 'core_owner_revision' => 1,
            'core_account_id' => (string) Str::ulid(), 'core_organization_id' => (string) Str::ulid(),
            'state' => 'active', 'policy_state' => 'active', 'verified_at' => now(), 'valid_until' => now()->addSeconds(30),
            'covered_until' => now()->addMonth(), 'history_guard_started_at' => now()->subDay()]);
        $loan = app(TenantContext::class)->run($tenant->id, function () use ($code) {
            $client = Client::factory()->create();
            return Loan::create(['client_id' => $client->id, 'code' => $code, 'status' => 'active',
                'start_date' => '2026-01-01', 'modality' => 'weekly', 'monthly_rate' => 5,
                'interest_mode' => 'simple', 'interest_base' => 'principal', 'days_in_month_convention' => 30,
                'installment_amount' => 100, 'principal_initial' => 1000, 'principal_outstanding' => 1000,
                'interest_accrued' => 0, 'fees_accrued' => 0, 'balance_total' => 1000,
                'enable_late_fees' => true, 'late_fee_daily_amount' => 10, 'late_fee_grace_period' => 0,
                'legal_auto_enabled' => false]);
        });
        config(['commercial.legacy_development_writes' => false]);
        return [$tenant, $owner, $account, $loan];
    }

    private function project(Tenant $tenant, User $owner, TenantCommercialAccount $account, string $mode, ?Carbon $cutoff = null): void
    {
        $cutoff ??= now();
        $this->remote[$tenant->public_id] = [
            'tenant' => $tenant->public_id, 'owner' => $owner->caona_user_id, 'revision' => 1, 'environment' => 'sandbox',
            'account_id' => $account->core_account_id, 'organization_id' => $account->core_organization_id,
            'state' => $mode === 'active' ? 'active' : ($mode === 'grace' ? 'past_due' : ($mode === 'blocked' ? 'blocked' : 'expired')),
            'covered_until' => $mode === 'active' ? now()->addMonth()->toIso8601String() : null,
            'coverage_started_at' => $mode === 'active' ? now()->toIso8601String() : null,
            'operational_policy' => ['revision' => 1, 'state' => $mode,
                'coverage_ended_at' => in_array($mode, ['grace','suspended']) ? $cutoff->copy()->subHours(72)->toIso8601String() : null,
                'grace_until' => $mode === 'grace' ? $cutoff->toIso8601String() : null,
                'suspension_at' => in_array($mode, ['grace','suspended']) ? $cutoff->toIso8601String() : null],
        ];
        app(WorkspaceCommercialService::class)->refreshOperationalProjection($tenant);
    }

    public function test_grace_is_bounded_and_outages_do_not_create_suspension(): void
    {
        [$tenant, $owner, $account] = $this->portfolio();
        $end = now()->addHour();
        $this->project($tenant, $owner, $account, 'grace', $end);
        $access = app(CommercialAccess::class);
        $this->assertSame('grace', $access->decision($tenant->id));
        $access->assertMessaging($tenant->id);
        $this->assertSame($end->toIso8601String(), $account->fresh()->grace_until->toIso8601String());
        unset($this->remote[$tenant->public_id]);
        Carbon::setTestNow(now()->addSeconds(31));
        $this->assertSame('sync_pending', $access->decision($tenant->id, false));
        app(WorkspaceCommercialService::class)->refreshOperationalProjection($tenant);
        $this->assertSame('core_unavailable', $access->decision($tenant->id));
        $this->assertNull($account->fresh()->accrual_suspended_at);
        $this->project($tenant, $owner, $account, 'grace', $end);
        $this->assertSame('grace', $access->decision($tenant->id));
        Carbon::setTestNow($end);
        $this->assertNotContains($access->decision($tenant->id, false), ['active','grace']);
    }

    public function test_cutoff_history_stays_fixed_while_internal_engine_continues(): void
    {
        [$tenant, $owner, $account, $loan] = $this->portfolio();
        $cutoff = now();
        $this->project($tenant, $owner, $account, 'suspended', $cutoff);
        $access = app(CommercialAccess::class);
        $this->assertSame('suspended', $access->decision($tenant->id));
        $context = app(TenantContext::class);
        $context->run($tenant->id, function () use ($access, $tenant, $loan) {
            $access->runInternal($tenant->id, 'continuity', fn () =>
                app(PaymentService::class)->postAccrualsThroughDueDates($loan->fresh(), now()->startOfDay()));
            $this->assertGreaterThan(0, (float) $loan->fresh()->balance_total - 1000);
            try { $loan->update(['status' => 'cancelled']); $this->fail('Direct write accepted'); }
            catch (CommercialWriteDenied) {}
            try { $access->assertMessaging($tenant->id); $this->fail('Messaging accepted'); }
            catch (CommercialWriteDenied) {}
        });
        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
        $this->get(route('dashboard'))->assertRedirect(route('portfolio.status'));
        $this->get(route('loans.show', $loan))->assertRedirect(route('history.show', ['kind' => 'loans', 'id' => $loan->id]));
        $this->get(route('history.show', ['kind' => 'loans', 'id' => $loan->id]))
            ->assertInertia(fn ($page) => $page->where('record.balance_total', '1000.00'));
        $this->get(route('history.export', ['kind' => 'loans']))->assertOk();
        $this->postJson(route('loans.payments.store', $loan), ['amount' => 10, 'method' => 'cash'],
            ['X-Presto-Tenant' => $tenant->public_id])->assertStatus(423);
    }

    public function test_late_unprovable_cutoff_never_returns_live_data(): void
    {
        [$tenant, $owner, $account, $loan] = $this->portfolio();
        $account->update(['history_guard_started_at' => now()->addSecond()]);
        $this->project($tenant, $owner, $account, 'suspended');
        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
        $this->get(route('history.show', ['kind' => 'loans', 'id' => $loan->id]))->assertStatus(423);
        $this->get(route('history.export', ['kind' => 'loans']))->assertStatus(423);
        $this->assertDatabaseHas('tenant_history_snapshots', ['tenant_id' => $tenant->id, 'status' => 'unavailable']);
    }

    public function test_historical_contract_matches_the_original_template_at_cutoff(): void
    {
        foreach ([false, true] as $custom) {
            [$tenant, $owner, $account, $loan] = $this->portfolio($custom ? 'CUSTOM' : 'DEFAULT');
            if ($custom) {
                app(TenantContext::class)->run($tenant->id, fn () => app(CommercialAccess::class)->run($tenant->id,
                    fn () => \App\Models\Setting::create(['key' => 'legal_contract_template',
                        'value' => 'Contrato {loan_code} {client_address} {legal_fee_amount} {today_date}'])));
            }
            $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
            $headers = ['X-Presto-Tenant' => $tenant->public_id];
            $original = $this->get(route('loans.legal-contract', $loan->id), $headers)->assertOk()->getContent();
            $this->assertStringContainsString($custom ? 'Contrato CUSTOM' : 'Gastos legales', $original);
            Carbon::setTestNow(now()->addSeconds(2));
            $this->project($tenant, $owner, $account, 'suspended');
            $frozen = $this->get(route('history.contract', $loan->id), $headers)->assertOk()->getContent();
            $this->assertSame($original, $frozen);
        }
    }

    public function test_archive_boundary_blocks_internal_work_and_renewal_requires_recovery(): void
    {
        [$tenant, $owner, $account, $loan] = $this->portfolio();
        $cutoff = now();
        $this->project($tenant, $owner, $account, 'suspended', $cutoff);
        Carbon::setTestNow($cutoff->copy()->addDays(90)->subSecond());
        $this->project($tenant, $owner, $account, 'suspended', $cutoff);
        $this->assertSame('suspended', app(CommercialAccess::class)->decision($tenant->id));
        Carbon::setTestNow($cutoff->copy()->addDays(90));
        $this->project($tenant, $owner, $account, 'suspended', $cutoff);
        $access = app(CommercialAccess::class);
        $this->assertSame('archived', $access->decision($tenant->id));
        app(TenantContext::class)->run($tenant->id, function () use ($access, $tenant) {
            try { $access->runInternal($tenant->id, 'continuity', fn () => null); $this->fail('Archived continuation'); }
            catch (CommercialWriteDenied $e) { $this->assertSame('archived', $e->reason); }
        });
        $this->project($tenant, $owner, $account, 'active');
        $this->assertSame('reactivating', $access->decision($tenant->id));
        try { $access->assertWritable($tenant->id); $this->fail('Early access'); }
        catch (CommercialWriteDenied) {}
        $recovery = app(CommercialAccrualRecovery::class);
        $this->assertSame(1, $recovery->resume($tenant->id));
        $this->assertSame(0, $recovery->resume($tenant->id));
        $this->assertSame('active', $access->decision($tenant->id));
        try { $access->assertMessaging($tenant->id); $this->fail('Messaging resumed before confirmation'); }
        catch (CommercialWriteDenied $e) { $this->assertSame('reconciliation_pending', $e->reason); }
        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
        $this->post(route('portfolio.reconciliation.confirm'), [], ['X-Presto-Tenant' => $tenant->public_id])->assertRedirect();
        $access->assertMessaging($tenant->id);
    }

    public function test_security_membership_and_portfolio_isolation_precede_history(): void
    {
        [$a, $owner, $account, $loan] = $this->portfolio('A');
        [$b, $other, $otherAccount, $otherLoan] = $this->portfolio('B');
        $this->project($a, $owner, $account, 'suspended');
        $this->actingAs($owner)->withSession(['tenant_id' => $a->id]);
        $this->get(route('history.show', ['kind' => 'loans', 'id' => $otherLoan->id]))->assertNotFound();
        $this->assertSame('active', app(CommercialAccess::class)->decision($b->id));
        $this->project($a, $owner, $account, 'blocked');
        $this->get(route('history.index', ['kind' => 'loans']))->assertStatus(423);
        $this->get(route('dashboard'))->assertStatus(403);
        TenantMembership::where('tenant_id', $a->id)->where('user_id', $owner->id)->update(['status' => 'revoked']);
        $this->getJson(route('history.index', ['kind' => 'loans']))->assertForbidden();
    }

    public function test_retroactive_payment_after_recovery_uses_existing_recalculation(): void
    {
        Carbon::setTestNow('2025-11-04 10:00:00');
        [$tenant, $owner, $account, $loan] = $this->portfolio();
        app(TenantContext::class)->run($tenant->id, fn () => app(CommercialAccess::class)->run($tenant->id,
            fn () => $loan->update(['start_date' => '2025-10-14', 'modality' => 'monthly', 'monthly_rate' => 15,
                'installment_amount' => 8000, 'principal_initial' => 25000, 'principal_outstanding' => 25000,
                'balance_total' => 25000, 'late_fee_daily_amount' => 100, 'late_fee_grace_period' => 3,
                'legal_auto_enabled' => true, 'legal_days_overdue_threshold' => 30, 'legal_entry_fee_amount' => 4000])));
        $this->project($tenant, $owner, $account, 'suspended');
        Carbon::setTestNow('2026-02-12 10:00:00');
        $this->project($tenant, $owner, $account, 'active');
        app(CommercialAccrualRecovery::class)->resume($tenant->id);
        app(TenantContext::class)->run($tenant->id, function () use ($loan) {
            $service = app(PaymentService::class);
            $service->registerPayment($loan->fresh(), Carbon::parse('2025-11-14'), 8000, 'cash');
            $this->assertTrue((bool) $loan->fresh()->legal_status);
            $payment = $service->registerPayment($loan->fresh(), Carbon::parse('2026-01-12'), 8000, 'cash');
            $this->assertSame('8000.00', $payment->amount);
            $this->assertSame('2026-01-12', $payment->paid_at->toDateString());
            $this->assertSame(2, $loan->payments()->count());
            $this->assertSame(1, $loan->ledgerEntries()->where('payment_id', $payment->id)->where('type', 'payment')->count());
            $this->assertFalse((bool) $loan->fresh()->legal_status);
            $this->assertFalse($loan->ledgerEntries()->where('type', 'legal_fee')->get()
                ->contains(fn ($entry) => data_get($entry->meta, 'reason') === 'legal_entry'));
            $this->assertGreaterThan(0, $loan->ledgerEntries()->where('type', 'fee_accrual')->count());
        });
        $this->assertNotNull($account->fresh()->reconciliation_required_at);
    }

    public function test_batches_do_not_skip_loans_or_duplicate_entries(): void
    {
        [$tenant, $owner, $account, $loan] = $this->portfolio('BATCH');
        config(['commercial.legacy_development_writes' => true]);
        app(TenantContext::class)->run($tenant->id, function () use ($loan) {
            for ($i = 1; $i <= 105; $i++) {
                $copy = $loan->replicate(['code']);
                $copy->code = 'BATCH-'.$i;
                $copy->modality = 'monthly';
                $copy->save();
            }
        });
        config(['commercial.legacy_development_writes' => false]);
        $this->project($tenant, $owner, $account, 'suspended');
        Carbon::setTestNow(now()->addDays(100));
        $this->project($tenant, $owner, $account, 'active');
        $recovery = app(CommercialAccrualRecovery::class);
        $this->assertSame(40, $recovery->resume($tenant->id, 40));
        $this->assertSame('reactivating', app(CommercialAccess::class)->decision($tenant->id));
        $this->assertSame(40, $recovery->resume($tenant->id, 40));
        $this->assertSame(26, $recovery->resume($tenant->id, 40));
        $this->assertSame(0, $recovery->resume($tenant->id, 40));
        $this->assertSame('active', app(CommercialAccess::class)->decision($tenant->id));
    }

    public function test_continuous_and_archived_portfolios_reach_the_same_contractual_ledger(): void
    {
        [$a, $owner, $account, $archivedLoan] = $this->portfolio('ARCHIVE');
        [$b, , $continuousAccount, $continuousLoan] = $this->portfolio('CONTINUOUS');
        $access = app(CommercialAccess::class);
        $context = app(TenantContext::class);
        foreach ([[$a, $archivedLoan], [$b, $continuousLoan]] as [$tenant, $loan]) {
            $context->run($tenant->id, fn () => $access->run($tenant->id, fn () =>
                $loan->update(['legal_auto_enabled' => true, 'legal_days_overdue_threshold' => 10,
                    'legal_entry_fee_amount' => 40, 'legal_fee_enabled' => true])));
        }
        $this->project($a, $owner, $account, 'suspended');
        Carbon::setTestNow(now()->addDays(100));
        $continuousAccount->update(['covered_until' => now()->addYear(), 'verified_at' => now(),
            'valid_until' => now()->addSeconds(30)]);
        $context->run($b->id, fn () => $access->runInternal($b->id, 'continuity', function () use ($continuousLoan) {
            app(PaymentService::class)->postAccrualsThroughDueDates($continuousLoan, now()->startOfDay());
            app(\App\Services\LegalStatusService::class)->moveToLegalIfNeeded($continuousLoan->fresh(), now()->startOfDay());
            app(\App\Services\LegalStatusService::class)->ensureLegalEntryFeeExists($continuousLoan->fresh(), now()->startOfDay());
        }));
        $this->project($a, $owner, $account, 'active');
        app(CommercialAccrualRecovery::class)->resume($a->id);
        $read = fn ($loan) => [$loan->fresh()->only(['balance_total','principal_outstanding','interest_accrued','fees_accrued','legal_status']),
            $loan->ledgerEntries()->get(['type','occurred_at','amount','principal_delta','interest_delta','fees_delta','balance_after'])
                ->map(fn ($entry) => $entry->toArray())->all()];
        $this->assertSame($context->run($b->id, fn () => $read($continuousLoan)),
            $context->run($a->id, fn () => $read($archivedLoan)));
    }

    public function test_expiry_during_write_rolls_back_and_internal_capability_cannot_edit_clients(): void
    {
        [$tenant, , $account, $loan] = $this->portfolio();
        $account->update(['covered_until' => now()->addSeconds(5)]);
        $access = app(CommercialAccess::class);
        app(TenantContext::class)->run($tenant->id, function () use ($tenant, $loan, $access) {
            try {
                $access->run($tenant->id, function () use ($loan) {
                    $loan->update(['status' => 'cancelled']);
                    Carbon::setTestNow(now()->addSeconds(6));
                });
                $this->fail('Expired transaction committed');
            } catch (CommercialWriteDenied) {}
            $this->assertSame('active', $loan->fresh()->status);
        });
        $account->update(['covered_until' => now()->addMonth(), 'verified_at' => now(), 'valid_until' => now()->addSeconds(30)]);
        app(TenantContext::class)->run($tenant->id, function () use ($tenant, $access) {
            try {
                $access->runInternal($tenant->id, 'continuity', fn () => Client::firstOrFail()->update(['notes' => 'forbidden']));
                $this->fail('Internal capability edited a client');
            } catch (CommercialWriteDenied $e) { $this->assertSame('internal_resource', $e->reason); }
        });
    }

    public function test_queued_email_is_not_sent_while_suspended(): void
    {
        [$tenant, $owner, $account, $loan] = $this->portfolio();
        $this->project($tenant, $owner, $account, 'suspended');
        Mail::fake();
        app(DeliverTenantEmail::class, ['tenantId' => $tenant->id, 'kind' => 'overdue', 'loanId' => $loan->id])
            ->handle(app(TenantContext::class), app(ArrearsCalculator::class));
        Mail::assertNothingSent();
    }
    public function test_verified_cutoff_remains_available_during_core_outage(): void
    {
        [$tenant, $owner, $account, $loan] = $this->portfolio();
        $this->project($tenant, $owner, $account, 'suspended');
        Carbon::setTestNow(now()->addSeconds(31));
        $this->remote = [];
        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
        // RefreshDatabase holds an outer transaction; exercise the refresh explicitly.
        app(WorkspaceCommercialService::class)->refreshOperationalProjection($tenant);
        $this->assertSame('core_unavailable', app(CommercialAccess::class)->decision($tenant->id));
        $this->get(route('loans.show', $loan))->assertRedirect(route('history.show', ['kind' => 'loans', 'id' => $loan->id]));
        $this->get(route('history.show', ['kind' => 'loans', 'id' => $loan->id]))
            ->assertInertia(fn ($page) => $page->where('record.balance_total', '1000.00'));
        $this->get(route('history.export', ['kind' => 'loans']))->assertOk();
        $this->postJson(route('loans.payments.store', $loan), ['amount' => 10, 'method' => 'cash'],
            ['X-Presto-Tenant' => $tenant->public_id])->assertStatus(423);
    }

    public function test_old_messages_and_conflicting_grace_do_not_reopen_a_suspended_portfolio(): void
    {
        [$tenant, $owner, $account, $loan] = $this->portfolio();
        $job = new DeliverTenantEmail($tenant->id, 'overdue', $loan->id);
        $this->project($tenant, $owner, $account, 'suspended');
        Carbon::setTestNow(now()->addDay());
        $this->project($tenant, $owner, $account, 'grace', now()->addHour());
        $this->assertSame('sync_pending', app(CommercialAccess::class)->decision($tenant->id));
        $this->project($tenant, $owner, $account, 'active');
        app(CommercialAccrualRecovery::class)->resume($tenant->id);
        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
        $this->post(route('portfolio.reconciliation.confirm'), [], ['X-Presto-Tenant' => $tenant->public_id])->assertRedirect();
        $access = app(CommercialAccess::class);
        try { $access->assertQueuedMessaging($tenant->id, $job->queuedAt); $this->fail('Stale message accepted'); }
        catch (CommercialWriteDenied $e) { $this->assertSame('stale_message', $e->reason); }
        Carbon::setTestNow(now()->addSecond());
        $access->assertQueuedMessaging($tenant->id, now()->timestamp);
        Mail::fake();
        $job->handle(app(TenantContext::class), app(ArrearsCalculator::class));
        Mail::assertNothingSent();
    }

    public function test_integral_recovery_requires_independent_approval_and_is_one_use(): void
    {
        [$tenant, $owner, $account, $loan] = $this->portfolio();
        [$other, $otherOwner, $otherAccount] = $this->portfolio('OTHER');
        $this->project($other, $otherOwner, $otherAccount, 'suspended');
        $this->project($tenant, $owner, $account, 'suspended');
        $operator = User::factory()->create(['password' => null]);
        $operator->forceFill(['caona_user_id' => (string) Str::ulid()])->save();
        \App\Models\PlatformOperator::create(['user_id' => $operator->id, 'active' => true, 'authorization_ref' => 'synthetic-approval']);
        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
        $headers = ['X-Presto-Tenant' => $tenant->public_id];
        $this->post(route('portfolio.recovery.request'), ['reference' => 'CASE-123', 'purpose' => 'portability'], $headers)
            ->assertRedirect();
        $request = \App\Models\PortfolioDataRecoveryRequest::sole();
        $this->postJson(route('platform.recovery.approve', $request->id), ['reference' => 'REVIEW-123'])->assertForbidden();
        $this->actingAs($operator)->post(route('platform.recovery.approve', $request->id),
            ['reference' => 'REVIEW-123'])->assertRedirect();
        $this->actingAs($otherOwner)->withSession(['tenant_id' => $other->id])
            ->postJson(route('portfolio.recovery.download', $request->id), [], ['X-Presto-Tenant' => $other->public_id])->assertNotFound();
        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
        $response = $this->post(route('portfolio.recovery.download', $request->id), [], $headers)->assertOk();
        $body = $response->streamedContent();
        $records = array_map(fn ($line) => json_decode($line, true), array_filter(explode("\n", $body)));
        $this->assertSame('complete', end($records)['kind']);
        $this->assertContains($loan->id, array_column(array_column(array_filter($records, fn ($r) => $r['kind'] === 'loans'), 'record'), 'id'));
        $this->assertSame('consumed', $request->fresh()->state);
        $this->postJson(route('portfolio.recovery.download', $request->id), [], $headers)->assertStatus(409);
        $this->assertDatabaseHas('commercial_events', ['tenant_id' => $tenant->id, 'event' => 'data_recovery.downloaded']);
    }

    public function test_integral_recovery_rechecks_security_and_operator_authority(): void
    {
        [$tenant, $owner, $account] = $this->portfolio();
        $this->project($tenant, $owner, $account, 'suspended');
        $operator = User::factory()->create(['password' => null]);
        $operator->forceFill(['caona_user_id' => (string) Str::ulid()])->save();
        $role = \App\Models\PlatformOperator::create(['user_id' => $operator->id, 'active' => true, 'authorization_ref' => 'synthetic-approval']);
        $service = app(\App\Commercial\PortfolioDataRecovery::class);
        $request = $service->request($tenant->id, $owner, 'CASE-456', 'support');
        $service->approve($request->id, $operator, 'REVIEW-456');
        $role->update(['active' => false]);
        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
        $headers = ['X-Presto-Tenant' => $tenant->public_id];
        $this->postJson(route('portfolio.recovery.download', $request->id), [], $headers)->assertForbidden();
        $role->update(['active' => true]);
        Carbon::setTestNow(now()->addSeconds(31));
        unset($this->remote[$tenant->public_id]);
        $this->postJson(route('portfolio.recovery.download', $request->id), [], $headers)->assertForbidden();
        $this->assertSame('core_unavailable', $account->fresh()->state);
        $this->project($tenant, $owner, $account, 'blocked');
        $this->postJson(route('portfolio.recovery.download', $request->id), [], $headers)->assertForbidden();
        $this->assertSame('approved', $request->fresh()->state);
    }

    public function test_membership_pages_do_not_share_operational_settings_after_suspension(): void
    {
        [$tenant, $owner, $account] = $this->portfolio();
        app(TenantContext::class)->run($tenant->id, fn () => app(CommercialAccess::class)->run($tenant->id,
            fn () => \App\Models\Setting::create(['key' => 'global_late_fee_daily_amount', 'value' => '123.45'])));
        $this->project($tenant, $owner, $account, 'suspended');
        $this->actingAs($owner)->withSession(['tenant_id' => $tenant->id]);
        $this->get(route('tenants.members'))->assertInertia(fn ($page) =>
            $page->missing('settings.global_late_fee_daily_amount')->where('smsPricing', null));
    }

    public function test_revoked_member_cannot_dispatch_manual_sms(): void
    {
        [$tenant, , , $loan] = $this->portfolio();
        $sender = User::factory()->create(['password' => null]);
        TenantMembership::create(['tenant_id' => $tenant->id, 'user_id' => $sender->id, 'role' => 'operator', 'status' => 'revoked']);
        app(TenantContext::class)->run($tenant->id, function () use ($loan, $sender) {
            try {
                app(\App\Services\SmsDispatchService::class)->send($loan->client, 'Synthetic message', $loan, 'manual', $sender);
                $this->fail('Revoked sender accepted');
            } catch (CommercialWriteDenied $e) { $this->assertSame('membership_revoked', $e->reason); }
        });
        $this->assertDatabaseCount('sms_notifications', 0);
    }

    public function test_conflicting_suspension_cannot_move_the_historical_cutoff(): void
    {
        [$tenant, $owner, $account] = $this->portfolio();
        $cutoff = now();
        $this->project($tenant, $owner, $account, 'suspended', $cutoff);
        Carbon::setTestNow(now()->addHour());
        $this->project($tenant, $owner, $account, 'suspended', now());
        $this->assertSame('sync_pending', app(CommercialAccess::class)->decision($tenant->id));
        $this->assertTrue($account->fresh()->accrual_suspended_at->equalTo($cutoff));
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('tenant_history_snapshots')
            ->where('tenant_id', $tenant->id)->count());
    }

}
