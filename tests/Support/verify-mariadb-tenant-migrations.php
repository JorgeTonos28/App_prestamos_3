<?php

// Run only against an empty, disposable local database. See the security audit guide.
use App\Models\Client;
use App\Models\Loan;
use App\Models\LoanLedgerEntry;
use App\Models\Payment;
use App\Models\SmsNotification;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
\Illuminate\Support\Facades\Http::preventStrayRequests();
config(['mail.default' => 'array', 'queue.default' => 'sync']);

function requireSmokeCondition(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$connection = config('database.connections.mysql');
requireSmokeCondition($app->environment('testing') && env('PRESTO_MIGRATION_SMOKE') === '1'
    && config('database.default') === 'mysql' && ($connection['host'] ?? null) === '127.0.0.1'
    && ($connection['database'] ?? null) === 'presto_phase1_migration_test'
    && empty($connection['url']) && empty($connection['unix_socket']),
    'Refusing to run outside the explicitly isolated migration database.');
requireSmokeCondition(str_starts_with(DB::selectOne('SELECT VERSION() AS version')->version, '11.4.')
    && str_contains(DB::selectOne('SELECT VERSION() AS version')->version, 'MariaDB'), 'MariaDB 11.4 is required.');
requireSmokeCondition(Schema::getTableListing() === [], 'The disposable database must be empty.');
requireSmokeCondition(Artisan::call('migrate', ['--force' => true]) === 0, 'Initial migration failed.');

config(['tenancy.enabled' => false]);
$client = Client::factory()->create();
$target = Loan::factory()->create(['client_id' => $client->id]);
$loan = Loan::factory()->create(['client_id' => $client->id, 'consolidated_into_loan_id' => $target->id,
    'principal_initial' => '12345.67', 'balance_total' => '12345.67']);
$payment = Payment::create(['loan_id' => $loan->id, 'client_id' => $client->id, 'paid_at' => '2026-01-10 00:00:00',
    'amount' => '12.34', 'method' => 'cash', 'applied_principal' => '12.34', 'applied_interest' => 0, 'applied_fees' => 0]);
LoanLedgerEntry::create(['loan_id' => $loan->id, 'payment_id' => $payment->id, 'triggered_by_payment_id' => null,
    'type' => 'payment', 'occurred_at' => '2026-01-10 00:00:00', 'amount' => '12.34', 'principal_delta' => '-12.34',
    'interest_delta' => 0, 'fees_delta' => 0, 'balance_after' => '12333.33']);

$snapshot = fn () => [
    DB::table('loans')->orderBy('id')->get(['id', 'client_id', 'consolidated_into_loan_id', 'principal_initial', 'balance_total'])->all(),
    DB::table('payments')->orderBy('id')->get(['id', 'loan_id', 'client_id', 'amount', 'paid_at'])->all(),
    DB::table('loan_ledger_entries')->orderBy('id')->get(['id', 'loan_id', 'payment_id', 'triggered_by_payment_id',
        'amount', 'principal_delta', 'interest_delta', 'fees_delta', 'balance_after', 'occurred_at'])->all(),
];
$before = serialize($snapshot());
$tenant = Tenant::create(['name' => 'Synthetic migration tenant']);
$args = ['--tenant' => $tenant->public_id, '--apply' => true];
requireSmokeCondition(Artisan::call('tenants:backfill-legacy', ['--tenant' => $tenant->public_id]) === 0
    && DB::table('clients')->whereNull('tenant_id')->exists(), 'Dry run changed ownership.');
requireSmokeCondition(Artisan::call('tenants:backfill-legacy', $args) === 0
    && Artisan::call('tenants:backfill-legacy', $args) === 0, 'Backfill failed or was not repeatable.');
requireSmokeCondition($before === serialize($snapshot()), 'Financial history changed.');
requireSmokeCondition(Artisan::call('migrate', ['--path' => 'database/tenancy-migrations', '--force' => true]) === 0,
    'Required ownership migration failed.');
(require database_path('tenancy-migrations/2026_12_26_000004_require_tenant_ownership.php'))->up();
requireSmokeCondition(!\App\Support\TenantSchema::nullable('clients', 'tenant_id'), 'Ownership is still nullable.');

Schema::table('sms_notifications', fn (Blueprint $table) => $table->dropUnique('sms_provider_reference_unique'));
config(['tenancy.enabled' => true]);
app(TenantContext::class)->run($tenant->id, function () use ($client, $loan) {
    $data = ['client_id' => $client->id, 'loan_id' => $loan->id, 'phone' => '8095551234', 'message' => 'Synthetic',
        'provider' => 'labsmobile', 'provider_subid' => 'duplicate-synthetic', 'status' => 'accepted',
        'notification_date' => today(), 'message_sequence' => 1];
    SmsNotification::create($data);
    $duplicate = SmsNotification::create([...$data, 'message_sequence' => 2]);
    $migration = require database_path('migrations/2026_12_26_000005_unique_sms_provider_reference.php');
    try {
        $migration->up();
        throw new LogicException('Duplicate references were incorrectly accepted.');
    } catch (RuntimeException $e) {
        requireSmokeCondition(str_contains($e->getMessage(), 'Duplicate SMS'), 'Unexpected migration failure.');
    }
    requireSmokeCondition(!Schema::hasIndex('sms_notifications', 'sms_provider_reference_unique', 'unique')
        && SmsNotification::where('provider_subid', 'duplicate-synthetic')->count() === 2,
        'Failed preflight altered the schema or rows.');
    $duplicate->delete();
    $migration->up();
    $migration->up();
    requireSmokeCondition(Schema::hasIndex('sms_notifications', 'sms_provider_reference_unique', 'unique'),
        'Unique provider index was not restored.');
});

echo "MariaDB 11.4 synthetic migration smoke passed.\n";