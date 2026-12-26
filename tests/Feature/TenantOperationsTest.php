<?php
namespace Tests\Feature;

use App\Models\Client;
use App\Models\Loan;
use App\Models\Setting;
use App\Models\SmsNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PaymentService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_financial_entries_and_settings_stay_in_their_portfolio(): void
    {
        config(['tenancy.enabled' => true]);
        $a = Tenant::create(['name' => 'A']);
        $b = Tenant::create(['name' => 'B']);
        $ctx = app(TenantContext::class);
        $loan = $ctx->run($a->id, function () {
            Setting::create(['key' => 'example', 'value' => 'A']);
            $client = Client::factory()->create();
            $loan = Loan::factory()->create(['client_id' => $client->id, 'status' => 'active',
                'start_date' => today(), 'enable_late_fees' => false]);
            $loan->ledgerEntries()->create(['type' => 'disbursement', 'occurred_at' => now(), 'amount' => 10000,
                'principal_delta' => 10000, 'interest_delta' => 0, 'fees_delta' => 0, 'balance_after' => 10000]);
            app(PaymentService::class)->registerPayment($loan, Carbon::now(), 1000, 'cash');
            return $loan->fresh();
        });
        $ctx->run($b->id, function () use ($ctx) {
            Setting::create(['key' => 'example', 'value' => 'B']);
            Cache::put($ctx->cacheKey('dashboard'), 'B', 60);
            $this->assertSame(0, Loan::count());
        });
        $ctx->run($a->id, function () use ($loan, $ctx) {
            $this->assertSame('A', Setting::where('key', 'example')->value('value'));
            $this->assertNull(Cache::get($ctx->cacheKey('dashboard')));
            $sum = $loan->ledgerEntries()->reorder()->selectRaw('SUM(principal_delta + interest_delta + fees_delta) AS total')->value('total');
            $this->assertEqualsWithDelta((float) $loan->balance_total, (float) $sum, 0.01);
            $this->assertSame(1, $loan->payments()->count());
            app(PaymentService::class)->deletePayment($loan->payments()->firstOrFail());
            $this->assertSame(0, $loan->payments()->count());
            $this->assertEqualsWithDelta(10000, (float) $loan->fresh()->balance_total, 0.01);
        });
    }

    public function test_reader_cannot_write_or_manage_members(): void
    {
        config(['tenancy.enabled' => true]);
        $tenant = Tenant::create(['name' => 'A']);
        $user = User::factory()->create();
        $tenant->memberships()->create(['user_id' => $user->id, 'role' => 'reader']);
        $this->actingAs($user)->withSession(['tenant_id' => $tenant->id]);
        $this->get(route('clients.index'))->assertOk();
        $this->post(route('clients.store'), [])->assertForbidden();
        $this->get(route('tenants.members'))->assertForbidden();
        $this->get(route('settings.edit'))->assertForbidden();
    }

    public function test_scheduled_work_requires_context_and_runs_per_tenant(): void
    {
        config(['tenancy.enabled' => true]);
        Tenant::create(['name' => 'A']);
        Tenant::create(['name' => 'B']);
        $this->assertSame(1, Artisan::call('loans:daily-accrual'));
        $this->assertSame(0, Artisan::call('tenants:run', ['task' => 'loans:daily-accrual']));
        $this->assertSame(1, Artisan::call('tenants:run', ['task' => 'unapproved']));
        $this->assertNull(app(TenantContext::class)->id());
    }

    public function test_webhook_authenticates_and_updates_only_the_matching_notification(): void
    {
        config(['tenancy.enabled' => true, 'services.labsmobile.webhook_token' => 'synthetic-token']);
        $a = Tenant::create(['name' => 'A']);
        $b = Tenant::create(['name' => 'B']);
        $ctx = app(TenantContext::class);
        $make = fn ($subid) => SmsNotification::create(['client_id' => Client::factory()->create()->id,
            'phone' => '0000000000', 'message' => 'test', 'provider' => 'labsmobile',
            'provider_subid' => $subid, 'status' => 'accepted', 'source' => 'manual',
            'notification_date' => today(), 'message_sequence' => 1]);
        $one = $ctx->run($a->id, fn () => $make('a'));
        $two = $ctx->run($b->id, fn () => $make('b'));
        $url = route('webhooks.labsmobile.delivery', ['subid' => 'a', 'status' => 'ok', 'acklevel' => 'handset']);
        $this->get($url.'&token=wrong')->assertForbidden();
        $this->get($url.'&token=synthetic-token')->assertNoContent();
        $this->assertSame('delivered', $ctx->run($a->id, fn () => $one->fresh()->status));
        $this->assertSame('accepted', $ctx->run($b->id, fn () => $two->fresh()->status));
    }

    public function test_legacy_backfill_is_dry_run_first_and_repeatable(): void
    {
        config(['tenancy.enabled' => false]);
        $client = Client::factory()->create();
        $loan = Loan::factory()->create(['client_id' => $client->id]);
        $target = Loan::factory()->create(['client_id' => $client->id]);
        $loan->update(['consolidated_into_loan_id' => $target->id]);
        $tenant = Tenant::create(['name' => 'Legacy']);
        $this->assertSame(0, Artisan::call('tenants:backfill-legacy', ['--tenant' => $tenant->public_id]));
        $this->assertNull(DB::table('clients')->where('id', $client->id)->value('tenant_id'));
        $args = ['--tenant' => $tenant->public_id, '--apply' => true];
        $this->assertSame(0, Artisan::call('tenants:backfill-legacy', $args));
        $this->assertSame(0, Artisan::call('tenants:backfill-legacy', $args));
        $this->assertSame($tenant->id, (int) DB::table('loans')->where('id', $loan->id)->value('tenant_id'));
        $this->assertSame($loan->balance_total, $loan->fresh()->balance_total);
    }
    public function test_provider_balance_is_not_exposed_to_a_tenant(): void
    {
        config(['tenancy.enabled' => true, 'services.labsmobile.username' => 'synthetic',
            'services.labsmobile.token' => 'synthetic']);
        $tenant = Tenant::create(['name' => 'A']);
        $user = User::factory()->create();
        $tenant->memberships()->create(['user_id' => $user->id, 'role' => 'owner']);
        $provider = $this->mock(\App\Services\LabsMobileSmsService::class);
        $provider->shouldNotReceive('balance');
        $provider->shouldReceive('countryPrice')->andReturn(1.0);
        $this->actingAs($user)->withSession(['tenant_id' => $tenant->id])
            ->get(route('settings.edit', ['tab' => 'sms']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('smsProvider.balance_visible', false)->where('smsProvider.balance', null));
        $this->post(route('settings.sms.balance'))->assertForbidden();
    }

    public function test_accrual_job_is_scoped_and_repeatable(): void
    {
        config(['tenancy.enabled' => true]);
        $this->travelTo(Carbon::parse('2026-04-02 09:00:00'));
        try {
            $a = Tenant::create(['name' => 'A']);
            $b = Tenant::create(['name' => 'B']);
            $ctx = app(TenantContext::class);
            $makeLoan = function () {
                $loan = Loan::factory()->create([
                    'status' => 'active', 'start_date' => '2026-03-01',
                    'last_accrual_date' => '2026-03-01', 'cutoff_anchor_date' => '2026-03-01',
                    'payment_accrual_mode' => 'cutoff_only', 'late_fee_cutoff_mode' => 'fixed_cutoff',
                    'enable_late_fees' => false, 'legal_auto_enabled' => false,
                ]);
                $loan->ledgerEntries()->create([
                    'type' => 'disbursement', 'occurred_at' => now()->subMonth(),
                    'amount' => 10000, 'principal_delta' => 10000, 'interest_delta' => 0,
                    'fees_delta' => 0, 'balance_after' => 10000,
                ]);
                return $loan;
            };
            $loanA = $ctx->run($a->id, $makeLoan);
            $loanB = $ctx->run($b->id, $makeLoan);
            $this->assertSame(0, $ctx->run($a->id, fn () => Artisan::call('loans:daily-accrual')));
            $this->assertSame(1, $ctx->run($a->id, fn () => $loanA->ledgerEntries()->where('type', 'interest_accrual')->count()));
            $this->assertSame(0, $ctx->run($b->id, fn () => $loanB->ledgerEntries()->where('type', 'interest_accrual')->count()));
            $this->assertSame(0, Artisan::call('tenants:run', ['task' => 'loans:daily-accrual']));
            $this->assertSame(0, Artisan::call('tenants:run', ['task' => 'loans:daily-accrual']));
            $this->assertSame(1, $ctx->run($a->id, fn () => $loanA->ledgerEntries()->where('type', 'interest_accrual')->count()));
            $this->assertSame(1, $ctx->run($b->id, fn () => $loanB->ledgerEntries()->where('type', 'interest_accrual')->count()));
            $this->assertSame(
                $ctx->run($a->id, fn () => $loanA->fresh()->balance_total),
                $ctx->run($b->id, fn () => $loanB->fresh()->balance_total),
            );
        } finally {
            $this->travelBack();
        }
    }

    public function test_legacy_preflight_rejects_a_ledger_payment_for_another_loan(): void
    {
        config(['tenancy.enabled' => false]);
        $client = Client::factory()->create();
        $one = Loan::factory()->create(['client_id' => $client->id]);
        $two = Loan::factory()->create(['client_id' => $client->id]);
        $payment = \App\Models\Payment::create([
            'loan_id' => $one->id, 'client_id' => $client->id, 'paid_at' => now(),
            'amount' => 50, 'method' => 'cash', 'applied_principal' => 50,
            'applied_interest' => 0, 'applied_fees' => 0,
        ]);
        \App\Models\LoanLedgerEntry::create([
            'loan_id' => $two->id, 'payment_id' => $payment->id, 'type' => 'payment',
            'occurred_at' => now(), 'amount' => 50, 'principal_delta' => -50,
            'interest_delta' => 0, 'fees_delta' => 0, 'balance_after' => 9950,
        ]);
        $tenant = Tenant::create(['name' => 'Legacy']);
        $args = ['--tenant' => $tenant->public_id];
        $this->assertSame(1, Artisan::call('tenants:backfill-legacy', $args));
        $this->assertSame(1, Artisan::call('tenants:backfill-legacy', [...$args, '--apply' => true]));
        $this->assertNull(DB::table('clients')->where('id', $client->id)->value('tenant_id'));
    }

}
