<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Loan;
use App\Models\LoanLedgerEntry;
use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class TenantMigrationAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.enabled' => false]);
    }

    public function test_database_engine_matches_the_isolated_test_configuration(): void
    {
        if ((string) env('PRESTO_ISOLATED_MARIADB') === '1') {
            $this->assertSame('mysql', DB::connection()->getDriverName());
            $this->assertSame('presto_phase1_audit_test', DB::connection()->getDatabaseName());
            $this->assertStringStartsWith('11.4.', DB::selectOne('SELECT VERSION() AS version')->version);
            $this->assertStringContainsString('MariaDB', DB::selectOne('SELECT VERSION() AS version')->version);
        } else {
            $this->assertSame('sqlite', DB::connection()->getDriverName());
        }
    }

    public function test_backfill_preserves_ids_decimals_dates_and_nullable_references_on_retry(): void
    {
        $client = Client::factory()->create();
        $first = Loan::factory()->create(['client_id' => $client->id, 'principal_initial' => '12345.67', 'balance_total' => '12345.67']);
        $target = Loan::factory()->create(['client_id' => $client->id]);
        $first->update(['consolidated_into_loan_id' => $target->id]);
        $payment = Payment::create([
            'loan_id' => $first->id, 'client_id' => $client->id, 'paid_at' => '2026-01-10 00:00:00',
            'amount' => '12.34', 'method' => 'cash', 'applied_principal' => '12.34', 'applied_interest' => 0, 'applied_fees' => 0,
        ]);
        LoanLedgerEntry::create([
            'loan_id' => $first->id, 'payment_id' => $payment->id, 'triggered_by_payment_id' => null,
            'type' => 'payment', 'occurred_at' => '2026-01-10 00:00:00', 'amount' => '12.34',
            'principal_delta' => '-12.34', 'interest_delta' => 0, 'fees_delta' => 0, 'balance_after' => '12333.33',
        ]);
        $columns = [
            'loans' => ['id', 'client_id', 'consolidated_into_loan_id', 'principal_initial', 'balance_total', 'start_date'],
            'payments' => ['id', 'loan_id', 'client_id', 'amount', 'paid_at'],
            'loan_ledger_entries' => ['id', 'loan_id', 'payment_id', 'triggered_by_payment_id', 'amount', 'principal_delta', 'interest_delta', 'fees_delta', 'balance_after', 'occurred_at'],
        ];
        $snapshot = fn () => collect($columns)->mapWithKeys(fn ($fields, $table) =>
            [$table => DB::table($table)->orderBy('id')->get($fields)->all()])->all();
        $before = $snapshot();
        $tenant = Tenant::create(['name' => 'Legacy synthetic']);
        $args = ['--tenant' => $tenant->public_id, '--apply' => true];
        $this->assertSame(0, Artisan::call('tenants:backfill-legacy', $args));
        $this->assertSame(0, Artisan::call('tenants:backfill-legacy', $args));
        $this->assertEquals($before, $snapshot());
        foreach (array_keys($columns) as $table) {
            $this->assertSame(0, DB::table($table)->whereNull('tenant_id')->count());
            $this->assertSame(0, DB::table($table)->where('tenant_id', '!=', $tenant->id)->count());
        }
    }

    public function test_inconsistent_consolidation_and_cycles_are_rejected_before_assignment(): void
    {
        $one = Client::factory()->create();
        $two = Client::factory()->create();
        $a = Loan::factory()->create(['client_id' => $one->id]);
        $b = Loan::factory()->create(['client_id' => $two->id]);
        // Simulate legacy records created before the new constraints existed.
        DB::table('loans')->where('id', $a->id)->update(['consolidated_into_loan_id' => $b->id]);
        $tenant = Tenant::create(['name' => 'Legacy synthetic']);
        $args = ['--tenant' => $tenant->public_id, '--apply' => true];
        $this->assertSame(1, Artisan::call('tenants:backfill-legacy', $args));
        $this->assertStringContainsString('Consolidation client mismatch', Artisan::output());
        try {
            (require database_path('migrations/2026_12_26_000006_guard_consolidation_client.php'))->up();
            $this->fail('Expected the consolidation migration to reject inconsistent rows.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('same client', $e->getMessage());
        }
        DB::table('loans')->where('id', $b->id)->update(['client_id' => $one->id, 'consolidated_into_loan_id' => $a->id]);
        $this->assertSame(1, Artisan::call('tenants:backfill-legacy', $args));
        $this->assertStringContainsString('Cyclic loan consolidation', Artisan::output());
        $this->assertSame(2, DB::table('clients')->whereNull('tenant_id')->count());
        $this->assertSame(2, DB::table('loans')->whereNull('tenant_id')->count());
    }

    public function test_failure_during_assignment_rolls_back_all_tables(): void
    {
        $client = Client::factory()->create();
        $loan = Loan::factory()->create(['client_id' => $client->id]);
        $tenant = Tenant::create(['name' => 'Legacy synthetic']);
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed) {
            $sql = strtolower($query->sql);
            if ($armed && str_starts_with($sql, 'update') && str_contains($sql, 'clients') && str_contains($sql, 'tenant_id')) {
                $armed = false;
                throw new RuntimeException('Synthetic failure after update');
            }
        });
        $this->assertSame(1, Artisan::call('tenants:backfill-legacy', ['--tenant' => $tenant->public_id, '--apply' => true]));
        $this->assertFalse($armed);
        $this->assertNull(DB::table('clients')->where('id', $client->id)->value('tenant_id'));
        $this->assertNull(DB::table('loans')->where('id', $loan->id)->value('tenant_id'));
    }

    public function test_ownership_constraint_refuses_unassigned_rows_before_ddl(): void
    {
        $client = Client::factory()->create();
        $migration = require database_path('tenancy-migrations/2026_12_26_000004_require_tenant_ownership.php');
        try {
            $migration->up();
            $this->fail('Expected unassigned ownership to be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('backfill', $e->getMessage());
        }
        $this->assertTrue(\App\Support\TenantSchema::nullable('clients', 'tenant_id'));
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'tenant_id' => null]);
    }

    public function test_schema_steps_can_be_rechecked_without_changing_existing_rows(): void
    {
        $client = Client::factory()->create();
        $loan = Loan::factory()->create(['client_id' => $client->id]);
        foreach ([
            '2026_12_26_000001_create_tenant_structure.php',
            '2026_12_26_000002_add_tenant_ownership.php',
            '2026_12_26_000003_add_tenant_relationship_constraints.php',
            '2026_12_26_000005_unique_sms_provider_reference.php',
            '2026_12_26_000006_guard_consolidation_client.php',
        ] as $file) {
            $migration = require database_path('migrations/'.$file);
            $migration->up();
        }
        $this->assertDatabaseHas('loans', ['id' => $loan->id, 'client_id' => $client->id, 'tenant_id' => null]);
    }
}