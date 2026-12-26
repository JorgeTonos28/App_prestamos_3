<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Loan;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\SmsNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantCapabilities;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TenantSecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenancy.enabled' => true,
            'tenancy.local_provisioning' => false,
            'services.labsmobile.username' => null,
            'services.labsmobile.token' => null,
            'services.labsmobile.cost_per_credit_dop' => 2.5,
        ]);
    }

    private function portfolio(string $name): Tenant
    {
        return Tenant::create(['name' => $name]);
    }

    private function member(Tenant $tenant, string $role): User
    {
        $user = User::factory()->create();
        $tenant->memberships()->create(['user_id' => $user->id, 'role' => $role, 'status' => 'active']);
        return $user;
    }

    private function loan(Tenant $tenant): Loan
    {
        return app(TenantContext::class)->run($tenant->id, function () {
            $client = Client::factory()->create(['phone' => '8095551234']);
            $loan = Loan::factory()->create([
                'client_id' => $client->id, 'code' => 'SAME', 'status' => 'active',
                'start_date' => today(), 'enable_late_fees' => false, 'legal_auto_enabled' => false,
            ]);
            $loan->ledgerEntries()->create([
                'type' => 'disbursement', 'occurred_at' => now(), 'amount' => '10000.00',
                'principal_delta' => '10000.00', 'interest_delta' => 0, 'fees_delta' => 0,
                'balance_after' => '10000.00',
            ]);
            return $loan;
        });
    }

    private function sms(Tenant $tenant, Loan $loan, string $reference): SmsNotification
    {
        return app(TenantContext::class)->run($tenant->id, fn () => SmsNotification::create([
            'client_id' => $loan->client_id, 'loan_id' => $loan->id, 'phone' => '8095551234',
            'message' => 'Synthetic', 'provider' => 'labsmobile', 'provider_subid' => $reference,
            'status' => 'accepted', 'source' => 'manual', 'notification_date' => today(), 'message_sequence' => 1,
        ]));
    }

    public function test_every_tenant_route_has_an_explicit_capability(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (!in_array('tenant', $route->gatherMiddleware(), true)) continue;
            $this->assertNotNull(TenantCapabilities::forRoute($route->getName()), $route->uri());
        }
        $this->assertFalse(TenantCapabilities::allows('owner', 'platform.sms.balance'));
        $this->assertFalse(TenantCapabilities::allows('admin', 'members.manage'));
        $this->assertTrue(TenantCapabilities::allows('operator', 'payments.record'));
        $this->assertFalse(TenantCapabilities::allows('operator', 'payments.reverse'));
        $this->assertFalse(TenantCapabilities::allows('reader', 'payments.record'));
        $this->assertFalse(TenantCapabilities::allows('owner', 'unrecognized.permission'));
    }

    public function test_operator_cannot_reverse_cancel_archive_adjust_or_charge(): void
    {
        $tenant = $this->portfolio('A');
        $user = $this->member($tenant, 'operator');
        $loan = $this->loan($tenant);
        $payment = app(TenantContext::class)->run($tenant->id, fn () => Payment::create([
            'loan_id' => $loan->id, 'client_id' => $loan->client_id, 'paid_at' => today(),
            'amount' => '10.25', 'method' => 'cash', 'applied_principal' => '10.25',
            'applied_interest' => 0, 'applied_fees' => 0,
        ]));
        $before = DB::table('loans')->where('id', $loan->id)->first();
        $ledger = DB::table('loan_ledger_entries')->where('loan_id', $loan->id)->get();
        $this->actingAs($user)->withTenant($tenant);
        $this->deleteJson(route('loans.payments.destroy', [$loan, $payment]))->assertForbidden();
        foreach (['loans.cancel', 'loans.adjustments.open', 'loans.adjustments.close', 'loans.legal-fees.store'] as $name) {
            $this->postJson(route($name, $loan), [])->assertForbidden();
        }
        $this->postJson(route('loans.archive'), ['loan_ids' => [$loan->id]])->assertForbidden();
        $this->deleteJson(route('clients.destroy', $loan->client_id))->assertForbidden();
        $this->postJson(route('settings.update'), ['app_name' => 'Changed'])->assertForbidden();
        $this->assertEquals($before, DB::table('loans')->where('id', $loan->id)->first());
        $this->assertEquals($ledger, DB::table('loan_ledger_entries')->where('loan_id', $loan->id)->get());
        $this->assertDatabaseHas('payments', ['id' => $payment->id]);
    }

    public function test_loan_creation_cannot_smuggle_consolidation_or_legal_charges(): void
    {
        $tenant = $this->portfolio('A');
        $operator = $this->member($tenant, 'operator');
        $loan = $this->loan($tenant);
        $payload = [
            'client_id' => $loan->client_id, 'start_date' => today()->toDateString(),
            'principal_initial' => 10000, 'modality' => 'monthly', 'monthly_rate' => 5,
            'days_in_month_convention' => 30, 'interest_mode' => 'simple', 'target_term_periods' => 4,
        ];
        $this->actingAs($operator)->withTenant($tenant);
        $this->postJson(route('loans.store'), [...$payload, 'consolidation_loan_ids' => [$loan->id]])->assertForbidden();
        $this->postJson(route('loans.store'), [...$payload, 'legal_fee_enabled' => true,
            'legal_fee_financed' => true, 'legal_fee_amount' => 500])->assertForbidden();
        $this->getJson(route('loans.create', ['consolidation_ids' => (string) $loan->id]))->assertForbidden();
        $this->assertDatabaseCount('loans', 1);
        $this->assertDatabaseCount('loan_ledger_entries', 1);
    }

    public function test_reader_and_admin_have_distinct_capabilities(): void
    {
        $tenant = $this->portfolio('A');
        $reader = $this->member($tenant, 'reader');
        $admin = $this->member($tenant, 'admin');
        $loan = $this->loan($tenant);
        $this->actingAs($reader)->withTenant($tenant);
        $this->get(route('loans.show', $loan))->assertOk();
        $this->get(route('loans.legal-contract', $loan))->assertOk();
        $this->postJson(route('loans.payments.store', $loan))->assertForbidden();
        $this->postJson(route('sms.send'))->assertForbidden();
        $this->actingAs($admin)->withTenant($tenant);
        $this->getJson(route('tenants.members'))->assertForbidden();
        $this->putJson(route('tenants.members.update', $reader->id), ['role' => 'owner', 'status' => 'active'])->assertForbidden();
        $this->get(route('settings.edit'))->assertOk();
        $this->postJson(route('settings.sms.balance'))->assertForbidden();
    }

    public function test_cross_portfolio_ids_cannot_be_read_exported_or_mutated(): void
    {
        $a = $this->portfolio('A');
        $b = $this->portfolio('B');
        $user = $this->member($a, 'owner');
        $loanA = $this->loan($a);
        $loanB = $this->loan($b);
        $smsA = $this->sms($a, $loanA, 'synthetic-a');
        $smsB = $this->sms($b, $loanB, 'synthetic-b');
        $paymentB = app(TenantContext::class)->run($b->id, fn () => Payment::create([
            'loan_id' => $loanB->id, 'client_id' => $loanB->client_id, 'paid_at' => today(),
            'amount' => 10, 'method' => 'cash', 'applied_principal' => 10, 'applied_interest' => 0, 'applied_fees' => 0,
        ]));
        $this->actingAs($user)->withTenant($a);
        $this->getJson(route('clients.show', $loanB->client_id))->assertNotFound();
        $this->getJson(route('loans.show', $loanB))->assertNotFound();
        $this->getJson(route('loans.legal-contract', $loanB))->assertNotFound();
        $this->getJson(route('loans.legal-summary', $loanB))->assertNotFound();
        $this->deleteJson(route('loans.payments.destroy', [$loanA, $paymentB]))->assertNotFound();
        $this->postJson(route('loans.archive'), ['loan_ids' => [$loanB->id]])->assertUnprocessable();
        $this->patchJson(route('clients.status', $loanB->client_id), ['status' => 'inactive'])->assertNotFound();
        $this->get(route('settings.edit'))->assertOk()->assertInertia(fn ($page) => $page
            ->has('smsHistory.data', 1)->where('smsHistory.data.0.id', $smsA->id));
        $this->assertDatabaseHas('sms_notifications', ['id' => $smsB->id, 'status' => 'accepted']);
        $this->assertDatabaseHas('clients', ['id' => $loanB->client_id, 'status' => 'active']);
        $this->assertDatabaseHas('payments', ['id' => $paymentB->id]);
    }

    public function test_revocation_downgrade_and_stale_tabs_are_rechecked(): void
    {
        $a = $this->portfolio('A');
        $b = $this->portfolio('B');
        $user = $this->member($a, 'owner');
        $b->memberships()->create(['user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
        $this->actingAs($user)->withTenant($a);
        $this->get(route('clients.index'))->assertOk();
        $a->memberships()->where('user_id', $user->id)->update(['role' => 'reader']);
        $this->postJson(route('loans.cancel', 123))->assertForbidden();
        $a->memberships()->where('user_id', $user->id)->update(['status' => 'revoked']);
        $this->getJson(route('clients.index'))->assertForbidden();
        $this->post(route('tenants.select', $b->public_id))->assertRedirect(route('dashboard'));
        // The old tab still sends A's public ID after the session selected B.
        $this->postJson(route('clients.store'), [])->assertStatus(409);
        $this->assertDatabaseCount('clients', 0);
        $this->withHeader('X-Presto-Tenant', $b->public_id)->get(route('clients.index'))->assertOk();
    }

    public function test_local_provisioning_is_disabled_by_default_and_cannot_run_in_production(): void
    {
        $tenant = $this->portfolio('A');
        $owner = $this->member($tenant, 'owner');
        $other = User::factory()->create();
        $this->actingAs($owner)->withTenant($tenant);
        $this->postJson(route('tenants.store'), ['name' => 'Unbilled'])->assertForbidden();
        $this->putJson(route('tenants.members.update', $other->id), ['role' => 'operator', 'status' => 'active'])->assertForbidden();
        config(['tenancy.local_provisioning' => true]);
        $this->putJson(route('tenants.members.update', $other->id), ['role' => 'operator', 'status' => 'active'])->assertNoContent();
        $this->postJson(route('tenants.store'), ['name' => 'Synthetic'])->assertRedirect(route('dashboard'));
        app()->detectEnvironment(fn () => 'production');
        try {
            $this->assertFalse(\App\Tenancy\LocalProvisioning::allowed());
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
        $this->assertDatabaseMissing('tenants', ['name' => 'Blocked']);
    }

    public function test_provider_secrets_tariff_and_balance_are_not_tenant_settings(): void
    {
        $tenant = $this->portfolio('A');
        $owner = $this->member($tenant, 'owner');
        app(TenantContext::class)->run($tenant->id, function () {
            foreach (['labsmobile_token', 'provider_token', 'sms_cost_per_credit'] as $key) {
                Setting::create(['key' => $key, 'value' => 'synthetic-secret']);
            }
            Setting::create(['key' => 'app_name', 'value' => 'Portfolio A']);
        });
        $notification = $this->sms($tenant, $this->loan($tenant), 'synthetic-private');
        app(TenantContext::class)->run($tenant->id, fn () => $notification->update([
            'provider_response' => ['token' => 'synthetic-provider-secret'],
            'delivery_details' => ['desc' => 'synthetic-provider-secret', 'diagnostic' => 'synthetic-provider-secret'],
            'error_message' => 'synthetic-provider-secret',
        ]));
        $this->actingAs($owner)->withTenant($tenant);
        $this->get(route('settings.edit'))->assertOk()->assertInertia(fn ($page) => $page
            ->missing('smsHistory.data.0.provider_response')->missing('smsHistory.data.0.delivery_details')
            ->missing('smsHistory.data.0.error_message')->where('smsHistory.data.0.delivery_diagnostic', null)
            ->where('settings.app_name', 'Portfolio A')
            ->missing('settings.labsmobile_token')->missing('settings.provider_token')
            ->missing('settings.sms_cost_per_credit')->where('smsProvider.balance', null)
            ->where('smsProvider.cost_per_credit_dop', 2.5));
        foreach (['labsmobile_token', 'provider_token', 'sms_cost_per_credit'] as $key) {
            $this->postJson(route('settings.update'), [$key => '999'])->assertUnprocessable();
        }
        $this->postJson(route('settings.sms.balance'))->assertForbidden();
        $this->postJson(route('settings.update'), ['email_sender_address' => 'spoof@example.test'])->assertUnprocessable();
        $this->assertDatabaseHas('settings', ['tenant_id' => $tenant->id, 'key' => 'sms_cost_per_credit', 'value' => 'synthetic-secret']);
    }

    public function test_shared_props_and_asset_routes_do_not_expose_private_configuration_or_active_files(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $tenant = $this->portfolio('A');
        $reader = $this->member($tenant, 'reader');
        $owner = $this->member($tenant, 'owner');
        app(TenantContext::class)->run($tenant->id, function () {
            Setting::create(['key' => 'admin_notification_email', 'value' => 'private@example.test']);
            Setting::create(['key' => 'legal_contract_template', 'value' => 'Private template']);
            Setting::create(['key' => 'logo_path', 'value' => '/cartera/archivos/logo.svg']);
        });
        \Illuminate\Support\Facades\Storage::disk('local')->put('tenants/'.$tenant->id.'/settings/logo.svg', '<svg></svg>');
        $this->actingAs($reader)->withTenant($tenant);
        $this->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
            ->missing('settings.admin_notification_email')->missing('settings.legal_contract_template'));
        $this->get('/cartera/archivos/logo.svg')->assertNotFound();
        $this->actingAs($owner)->withTenant($tenant)->withHeader('Accept', 'application/json');
        $this->post(route('settings.update'), [
            'logo' => \Illuminate\Http\UploadedFile::fake()->createWithContent('logo.svg', '<svg></svg>'),
        ])->assertUnprocessable();
    }

    public function test_client_with_financial_history_cannot_be_deleted(): void
    {
        $tenant = $this->portfolio('A');
        $owner = $this->member($tenant, 'owner');
        $loan = $this->loan($tenant);
        $this->actingAs($owner)->withTenant($tenant)
            ->deleteJson(route('clients.destroy', $loan->client_id))->assertUnprocessable();
        $this->assertDatabaseHas('clients', ['id' => $loan->client_id, 'deleted_at' => null]);
        $this->assertDatabaseHas('loan_ledger_entries', ['loan_id' => $loan->id, 'type' => 'disbursement']);
    }

    public function test_uncertain_or_duplicate_provider_response_never_retries_a_send(): void
    {
        config([
            'services.labsmobile.username' => 'synthetic',
            'services.labsmobile.token' => 'synthetic',
            'services.labsmobile.endpoint' => 'https://sms.invalid/send',
            'services.labsmobile.test_mode' => true,
            'services.labsmobile.ack_url' => null,
            'services.labsmobile.webhook_token' => null,
        ]);
        $tenant = $this->portfolio('A');
        $loan = $this->loan($tenant);
        $ctx = app(TenantContext::class);
        \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response([], 503));
        $ctx->run($tenant->id, function () use ($loan) {
            try {
                app(\App\Services\SmsDispatchService::class)->send(Client::findOrFail($loan->client_id), 'Synthetic', $loan);
                $this->fail('Expected an uncertain delivery.');
            } catch (\App\Services\SmsDeliveryUncertain) {
                $this->assertSame('unknown', SmsNotification::sole()->status);
            }
        });
        \Illuminate\Support\Facades\Http::assertSentCount(1);

        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response(['code' => 0, 'subid' => 'duplicate']));
        $ctx->run($tenant->id, function () use ($loan) {
            $client = Client::findOrFail($loan->client_id);
            $dispatch = app(\App\Services\SmsDispatchService::class);
            $dispatch->send($client, 'First synthetic', $loan);
            try {
                $dispatch->send($client, 'Second synthetic', $loan);
                $this->fail('Expected a duplicate reference rejection.');
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                $this->assertSame(2, SmsNotification::where('status', 'unknown')->count());
                $this->assertSame(1, SmsNotification::where('provider_subid', 'duplicate')->count());
            }
        });
        \Illuminate\Support\Facades\Http::assertSentCount(2);
    }

    public function test_queued_email_revalidates_tenant_and_never_restores_another_portfolio(): void
    {
        $a = $this->portfolio('A');
        $b = $this->portfolio('B');
        $loanA = $this->loan($a);
        $loanB = $this->loan($b);
        $ctx = app(TenantContext::class);
        $ctx->run($a->id, fn () => Setting::create(['key' => 'admin_notification_email', 'value' => 'a@example.test']));
        config(['mail.from.address' => 'platform@example.test']);
        $ctx->run($a->id, fn () => Setting::create(['key' => 'email_sender_address', 'value' => 'spoof@example.test']));
        $ctx->run($b->id, fn () => Setting::create(['key' => 'admin_notification_email', 'value' => 'b@example.test']));
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Queue::fake();
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('loans:send-overdue-emails'));
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('loans:send-admin-status-summary'));
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('labsmobile:send-test', ['phone' => '8095551234']));
        $ctx->run($a->id, fn () => \Illuminate\Support\Facades\Artisan::call('loans:send-admin-status-summary'));
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\DeliverTenantEmail::class,
            fn ($job) => $job->tenantId === $a->id && $job->kind === 'summary');

        $calculator = $this->mock(\App\Services\ArrearsCalculator::class);
        $calculator->shouldReceive('calculate')->andReturn(['amount' => 10, 'display_amount' => 10, 'days' => 2]);
        (new \App\Jobs\DeliverTenantEmail($a->id, 'overdue', $loanB->id))->handle($ctx, $calculator);
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        (new \App\Jobs\DeliverTenantEmail($a->id, 'overdue', $loanA->id))->handle($ctx, $calculator);
        (new \App\Jobs\DeliverTenantEmail($a->id, 'summary'))->handle($ctx, $calculator);
        $b->update(['status' => 'inactive']);
        (new \App\Jobs\DeliverTenantEmail($b->id, 'summary'))->handle($ctx, $calculator);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\OverdueLoanMail::class,
            fn ($mail) => $mail->loan->id === $loanA->id && $mail->senderAddress === 'platform@example.test');
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\AdminLoanStatusSummaryMail::class,
            fn ($mail) => $mail->hasTo('a@example.test'));
        \Illuminate\Support\Facades\Mail::assertSentCount(2);
        $this->assertNull($ctx->id());
    }

    public function test_overdue_sms_is_claimed_once_per_client_and_day(): void
    {
        config([
            'services.labsmobile.username' => 'synthetic', 'services.labsmobile.token' => 'synthetic',
            'services.labsmobile.endpoint' => 'https://sms.invalid/send', 'services.labsmobile.test_mode' => true,
            'services.labsmobile.ack_url' => null, 'services.labsmobile.webhook_token' => null,
        ]);
        \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response(['code' => 0, 'subid' => 'one-overdue']));
        $tenant = $this->portfolio('A');
        $loan = $this->loan($tenant);
        app(TenantContext::class)->run($tenant->id, function () use ($loan) {
            $client = Client::findOrFail($loan->client_id);
            $dispatch = app(\App\Services\SmsDispatchService::class);
            $dispatch->send($client, 'Synthetic', $loan, 'overdue');
            try {
                $dispatch->send($client, 'Synthetic', $loan, 'overdue');
                $this->fail('Expected the duplicate claim to be rejected.');
            } catch (\App\Services\DuplicateOverdueSms) {
                $this->assertSame(1, SmsNotification::count());
            }
        });
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_callback_is_authenticated_deduplicated_and_never_downgrades_delivery(): void
    {
        config(['services.labsmobile.webhook_token' => 'synthetic-token']);
        $a = $this->portfolio('A');
        $b = $this->portfolio('B');
        $one = $this->sms($a, $this->loan($a), 'callback-a');
        $two = $this->sms($b, $this->loan($b), 'callback-b');
        $params = ['token' => 'synthetic-token', 'subid' => 'callback-a', 'status' => 'ok', 'acklevel' => 'handset', 'msisdn' => '8095551234'];
        $url = route('webhooks.labsmobile.delivery', $params);
        $this->get(route('webhooks.labsmobile.delivery', [...$params, 'token' => 'wrong']))->assertForbidden();
        $this->get(route('webhooks.labsmobile.delivery', [...$params, 'msisdn' => '8095559999']))->assertStatus(409);
        $this->get($url)->assertNoContent();
        $this->get($url)->assertNoContent();
        $this->get(route('webhooks.labsmobile.delivery', [...$params, 'status' => 'ko', 'acklevel' => 'operator']))->assertNoContent();
        $ctx = app(TenantContext::class);
        $ctx->run($a->id, function () use ($one) {
            $one->refresh();
            $this->assertSame('delivered', $one->status);
            $this->assertCount(2, $one->delivery_details['events']);
        });
        $this->assertSame('accepted', $ctx->run($b->id, fn () => $two->fresh()->status));
    }
}