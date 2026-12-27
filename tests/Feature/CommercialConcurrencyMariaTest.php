<?php

namespace Tests\Feature;

use App\Commercial\CommercialFailure;
use App\Commercial\WorkspaceCommercialService;
use App\Models\Tenant;
use App\Models\Client;
use App\Models\Loan;
use App\Models\TenantCommercialAccount;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CommercialConcurrencyMariaTest extends TestCase
{
    private array $users = [];
    private ?Tenant $tenant = null;
    private bool $financialFixture = false;

    protected function setUp(): void
    {
        parent::setUp();
        $connection = config('database.connections.mysql');
        if (config('database.default') !== 'mysql' || (string) env('PRESTO_ISOLATED_MARIADB') !== '1'
            || ($connection['host'] ?? null) !== '127.0.0.1' || ($connection['database'] ?? null) !== 'presto_phase1_audit_test'
            || !empty($connection['url']) || !empty($connection['unix_socket'])) {
            $this->markTestSkipped('Requires explicitly isolated MariaDB.');
        }
        $this->assertStringContainsString('MariaDB', DB::selectOne('SELECT VERSION() AS version')->version);
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
    }

    protected function tearDown(): void
    {
        if ($this->tenant) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            $id = $this->tenant->id;
            if ($this->financialFixture) {
                DB::table('loan_ledger_entries')->where('tenant_id', $id)->delete();
                DB::table('loans')->where('tenant_id', $id)->delete();
                DB::table('clients')->where('tenant_id', $id)->delete();
            }
            $accounts = DB::table('tenant_commercial_accounts')->where('tenant_id', $id)->pluck('id');
            DB::table('commercial_checkout_attempts')->whereIn('commercial_account_id', $accounts)->delete();
            DB::table('commercial_owner_transfers')->whereIn('commercial_account_id', $accounts)->delete();
            DB::table('commercial_events')->where('tenant_id', $id)->delete();
            DB::table('identity_audit_events')->where('tenant_id', $id)->delete();
            DB::table('tenant_commercial_accounts')->where('tenant_id', $id)->delete();
            DB::table('tenant_memberships')->where('tenant_id', $id)->delete();
            DB::table('tenants')->where('id', $id)->delete();
            DB::table('users')->whereIn('id', $this->users)->delete();
        }
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $this->tenant = Tenant::create(['name' => 'Synthetic commercial race']);
        foreach (['A', 'B'] as $name) {
            $user = User::forceCreate(['name' => $name, 'email' => Str::uuid().'@example.test',
                'password' => null, 'caona_user_id' => (string) Str::ulid()]);
            $this->users[] = $user->id;
            TenantMembership::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
        }
        [$a, $b] = $this->users;
        TenantCommercialAccount::create(['tenant_id' => $this->tenant->id, 'owner_user_id' => $a, 'environment' => 'sandbox',
            'owner_revision' => 1, 'core_owner_revision' => 1, 'core_account_id' => (string) Str::ulid(),
            'core_organization_id' => (string) Str::ulid(), 'state' => 'unknown']);
        return [$a, $b];
    }

    private function race(array $operations): array
    {
        DB::beginTransaction();
        DB::table('tenants')->where('id', $this->tenant->id)->lockForUpdate()->first();
        $processes = [];
        try {
            $env = ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('x', 32)),
                'PRESTO_ISOLATED_MARIADB' => '1', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1',
                'DB_PORT' => (string) config('database.connections.mysql.port'), 'DB_DATABASE' => 'presto_phase1_audit_test',
                'DB_USERNAME' => (string) config('database.connections.mysql.username'),
                'DB_PASSWORD' => (string) config('database.connections.mysql.password'), 'DB_URL' => '', 'DB_SOCKET' => '',
                'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array'];
            foreach ($operations as $operation) {
                $process = new Process([PHP_BINARY, '-d', 'extension=sodium', base_path('tests/Support/commercial-race-worker.php')], base_path(), $env);
                $process->setInput(json_encode($operation + ['tenant' => $this->tenant->id, 'clock' => \Carbon\Carbon::hasTestNow() ? now()->toIso8601String() : null], JSON_THROW_ON_ERROR));
                $process->setTimeout(180);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 20;
            foreach ($processes as $process) {
                while (!str_contains($process->getOutput(), "ready\n") && $process->isRunning() && microtime(true) < $deadline) usleep(20000);
                $this->assertStringContainsString("ready\n", $process->getOutput());
            }
            usleep(250000);
            DB::commit();
            $results = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), 'Synthetic commercial worker failed.');
                $lines = explode("\n", trim($process->getOutput()));
                $results[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR)['result'];
            }
            return $results;
        } finally {
            if (DB::transactionLevel() > 0) DB::rollBack();
            foreach ($processes as $process) if ($process->isRunning()) $process->stop(1);
        }
    }

    public function test_checkout_and_transfer_serialize_on_the_same_portfolio(): void
    {
        [$a, $b] = $this->fixture();
        [$transfer, $checkout] = $this->race([
            ['operation' => 'transfer', 'actor' => $a, 'target' => $b],
            ['operation' => 'attempt', 'actor' => $a, 'offer' => (string) Str::ulid()],
        ]);
        $this->assertSame('ok', $transfer);
        $this->assertContains($checkout, ['ok', 'transfer_pending']);
        $this->assertDatabaseHas('commercial_owner_transfers', ['state' => 'pending']);
        $this->assertDatabaseHas('tenant_commercial_accounts', ['owner_user_id' => $a, 'owner_revision' => 1]);
        $this->assertSame($checkout === 'ok' ? 1 : 0, DB::table('commercial_checkout_attempts')->count());
    }

    public function test_transfer_and_target_revocation_serialize(): void
    {
        [$a, $b] = $this->fixture();
        [$transfer, $revoke] = $this->race([
            ['operation' => 'transfer', 'actor' => $a, 'target' => $b],
            ['operation' => 'revoke', 'actor' => $a, 'target' => $b],
        ]);
        $this->assertSame('ok', $revoke);
        $this->assertContains($transfer, ['ok', 'owner_required']);
        $this->assertDatabaseHas('tenant_memberships', ['tenant_id' => $this->tenant->id, 'user_id' => $b, 'status' => 'revoked']);
        $this->assertDatabaseHas('tenant_commercial_accounts', ['owner_user_id' => $a, 'owner_revision' => 1]);
        $this->assertSame($transfer === 'ok' ? 1 : 0, DB::table('commercial_owner_transfers')->count());
    }

    public function test_checkout_and_owner_revocation_serialize_and_later_attempt_is_denied(): void
    {
        [$a, $b] = $this->fixture();
        [$checkout, $revoke] = $this->race([
            ['operation' => 'attempt', 'actor' => $a, 'offer' => (string) Str::ulid()],
            ['operation' => 'revoke', 'actor' => $b, 'target' => $a],
        ]);
        $this->assertSame('ok', $revoke);
        $this->assertContains($checkout, ['ok', 'owner_required']);
        $this->assertSame($checkout === 'ok' ? 1 : 0, DB::table('commercial_checkout_attempts')->count());
        $this->expectException(CommercialFailure::class);
        app(WorkspaceCommercialService::class)->attempt($this->tenant, User::findOrFail($a), (string) Str::ulid());
    }

    public function test_concurrent_recovery_posts_each_contractual_period_once(): void
    {
        \Carbon\Carbon::setTestNow(now());
        [$owner] = $this->fixture();
        $this->financialFixture = true;
        config(['tenancy.enabled' => true, 'commercial.legacy_development_writes' => true]);
        $loan = app(\App\Tenancy\TenantContext::class)->run($this->tenant->id, function () {
            $client = Client::factory()->create();
            return Loan::create(['client_id' => $client->id, 'code' => 'RACE', 'status' => 'active',
                'start_date' => now()->subDays(50)->toDateString(), 'modality' => 'weekly', 'monthly_rate' => 5,
                'interest_mode' => 'simple', 'interest_base' => 'principal', 'days_in_month_convention' => 30,
                'installment_amount' => 100, 'principal_initial' => 1000, 'principal_outstanding' => 1000,
                'interest_accrued' => 0, 'fees_accrued' => 0, 'balance_total' => 1000,
                'enable_late_fees' => true, 'late_fee_daily_amount' => 10, 'late_fee_grace_period' => 0,
                'legal_auto_enabled' => false]);
        });
        app(\App\Tenancy\TenantContext::class)->run($this->tenant->id, function () use ($loan) {
            for ($i = 1; $i <= 105; $i++) {
                $copy = $loan->replicate(['code']);
                $copy->code = 'RACE-'.$i;
                $copy->modality = 'monthly';
                $copy->save();
            }
        });
        TenantCommercialAccount::where('tenant_id', $this->tenant->id)->update([
            'state' => 'active', 'policy_state' => 'active', 'verified_at' => now(), 'valid_until' => now()->addSeconds(30),
            'covered_until' => now()->addMonth(), 'history_guard_started_at' => now()->subMonths(2), 'accrual_suspended_at' => now()->subMonth(),
            'accrual_resume_requested_at' => now(),
        ]);
        $this->assertSame(['ok', 'ok'], $this->race([
            ['operation' => 'resume', 'actor' => $owner], ['operation' => 'resume', 'actor' => $owner],
        ]));
        config(['tenancy.enabled' => true, 'commercial.enabled' => true, 'commercial.legacy_development_writes' => false]);
        app(\App\Commercial\CommercialAccrualRecovery::class)->resume($this->tenant->id, 100);
        $this->assertSame(106, DB::table('loan_ledger_entries')->where('tenant_id', $this->tenant->id)->distinct()->count('loan_id'));
        $entries = DB::table('loan_ledger_entries')->where('loan_id', $loan->id)->get();
        $this->assertGreaterThan(0, $entries->count());
        $this->assertSame($entries->count(), $entries->groupBy(fn ($entry) => $entry->type.'|'.$entry->occurred_at)->count());
        $this->assertNotNull(TenantCommercialAccount::where('tenant_id', $this->tenant->id)->value('accrual_resumed_at'));
    }
}
