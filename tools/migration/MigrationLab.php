<?php

use App\Commercial\CommercialAccess;
use App\Commercial\CommercialWriteDenied;
use App\Commercial\WorkspaceCommercialService;
use App\Identity\CoreProfile;
use App\Identity\LocalIdentityLinker;
use App\Models\Client;
use App\Models\Loan;
use App\Models\TenantCommercialAccount;
use App\Models\Tenant;
use App\Services\LegalContractRenderer;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

final class MigrationLab
{
    private const TABLES = ['users', 'clients', 'loans', 'payments', 'loan_ledger_entries', 'loan_refinances', 'loan_adjustments', 'sms_notifications', 'settings'];
    private const OWNED = ['clients', 'loans', 'payments', 'loan_ledger_entries', 'loan_refinances', 'loan_adjustments', 'sms_notifications', 'settings'];
    private const PUBLIC_ID = '01J00000000000000000000001';
    private const OTHER_ID = '01J00000000000000000000002';
    private const TENANT = 7001;
    private const OTHER = 7002;
    private const QUARANTINE = ['labsmobile_api_key'];
    private const MONEY = [
        'loans' => ['principal_initial', 'principal_outstanding', 'interest_accrued', 'fees_accrued', 'balance_total'],
        'payments' => ['amount', 'applied_principal', 'applied_interest', 'applied_fees'],
        'loan_ledger_entries' => ['amount', 'principal_delta', 'interest_delta', 'fees_delta'],
        'loan_refinances' => ['payoff_amount'],
    ];
    private const EXTRA_DECIMALS = [
        'loans' => ['monthly_rate' => 2, 'installment_amount' => 2, 'legal_fee_amount' => 2,
            'late_fee_daily_amount' => 2, 'legal_entry_fee_amount' => 2],
        'loan_ledger_entries' => ['balance_after' => 2],
        'sms_notifications' => ['credits_used' => 4, 'estimated_cost' => 4],
    ];

    public function __construct(private string $root, private string $stage, private string $driver) {}

    private function command(string $name, array $options = [], bool $success = true): void
    {
        $code = Artisan::call($name, $options);
        requireLab(($code === 0) === $success, 'command_'.str_replace([':', '-'], '_', $name));
    }

    private function selectMoney($query, array $columns)
    {
        $grammar = DB::connection()->getQueryGrammar();
        $type = $this->driver === 'mysql' ? 'CHAR' : 'TEXT';
        foreach ($columns as $column) {
            $query->selectRaw('CAST('.$grammar->wrap($column).' AS '.$type.') AS '.$grammar->wrap('__minor_'.$column));
        }
        return $query;
    }

    private function minor(object|array $row, string $column): int
    {
        $key = '__minor_'.$column;
        return MinorUnits::parse(is_array($row) ? $row[$key] : $row->$key);
    }

    public function inventory(): array
    {
        $result = [];
        foreach (self::TABLES as $table) {
            $columns = [];
            foreach (Schema::getColumns($table) as $column) {
                $columns[] = ['name' => $column['name'], 'type' => $column['type_name'],
                    'definition' => $column['type'], 'nullable' => $column['nullable']];
            }
            $indexes = array_map(fn ($i) => ['columns' => $i['columns'], 'unique' => $i['unique'], 'primary' => $i['primary']], Schema::getIndexes($table));
            $foreign = array_map(fn ($f) => ['columns' => $f['columns'], 'table' => $f['foreign_table'],
                'references' => $f['foreign_columns'], 'delete' => $f['on_delete'], 'update' => $f['on_update']], Schema::getForeignKeys($table));
            $result[$table] = ['columns' => $columns, 'indexes' => $indexes, 'foreign_keys' => $foreign];
        }
        $catalog = array_column(Schema::getTables(), 'name');
        sort($catalog);
        $migrations = DB::table('migrations')->orderBy('batch')->orderBy('migration')->pluck('migration')->all();
        return ['database_tables' => $catalog, 'migrations' => $migrations, 'domain_tables' => $result];
    }

    public function seed(): array
    {
        requireLab($this->stage === 'legacy' && !Schema::hasTable('users'), 'seed_not_empty');
        $files = array_values(array_filter(glob(database_path('migrations/*.php')),
            fn ($file) => basename($file) < '2026_12_26_000001'));
        sort($files);
        $this->command('migrate', ['--path' => $files, '--realpath' => true, '--force' => true]);
        LegacyFixture::seed($this->root);
        return ['legacy_migrations' => count($files), 'driver' => $this->driver];
    }

    public function snapshot(): array
    {
        $manifest = $this->root.'/manifest.json';
        $columns = is_file($manifest) ? json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR) : [];
        if (!$columns) {
            requireLab($this->stage === 'legacy', 'manifest_missing');
            foreach (self::TABLES as $table) {
                $columns[$table] = array_values(array_diff(Schema::getColumnListing($table),
                    ['tenant_id', 'password', 'remember_token', ...($table === 'users' ? ['updated_at'] : [])]));
                sort($columns[$table]);
            }
        }
        $tables = [];
        foreach (self::TABLES as $table) {
            $query = DB::table($table)->select($columns[$table])->orderBy('id');
            $scales = array_fill_keys(self::MONEY[$table] ?? [], 2) + (self::EXTRA_DECIMALS[$table] ?? []);
            $this->selectMoney($query, array_keys($scales));
            $hash = hash_init('sha256');
            $count = 0;
            $sums = array_fill_keys(self::MONEY[$table] ?? [], 0);
            foreach ($query->cursor() as $record) {
                $row = (array) $record;
                if ($table === 'settings' && !TenantSettings::permits($row['key'])) {
                    requireLab(in_array($row['key'], self::QUARANTINE, true), 'unclassified_setting');
                    continue;
                }
                if ($table === 'settings' && in_array($row['key'], ['logo_path', 'dark_logo_path', 'favicon_path'], true)) {
                    $row['value'] = 'asset:'.basename($row['value']);
                }
                foreach ($scales as $column => $scale) {
                    $raw = $row['__minor_'.$column];
                    $value = $raw === null ? null : MinorUnits::parse($raw, $scale);
                    if (array_key_exists($column, $sums)) {
                        requireLab($value !== null, 'null_money');
                        $sums[$column] = MinorUnits::sum($sums[$column], $value);
                    }
                    // Hash decimals by their exact scaled integer representation as well.
                    $row[$column] = $value;
                    unset($row['__minor_'.$column]);
                }
                hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n");
                $count++;
            }
            $tables[$table] = ['count' => $count, 'sha256' => hash_final($hash), 'minor_units' => $sums];
        }
        $render = function () {
            $hash = hash_init('sha256');
            $count = 0;
            foreach (Loan::with(['client' => fn ($q) => $q->withTrashed()])->orderBy('id')->get() as $loan) {
                $document = app(LegalContractRenderer::class)->render($loan, Illuminate\Support\Carbon::parse('2025-03-15', 'UTC'));
                hash_update($hash, strlen($document).':'.$document);
                $count++;
            }
            return ['count' => $count, 'sha256' => hash_final($hash)];
        };
        if (!Schema::hasColumn('loans', 'tenant_id')) {
            config(['tenancy.enabled' => false]);
            try { $documents = $render(); } finally { config(['tenancy.enabled' => true]); }
        } else {
            $documents = app(TenantContext::class)->run(self::TENANT, $render);
        }
        return ['columns' => $columns, 'tables' => $tables, 'rendered_contracts' => $documents];
    }

    public function upgrade(): array
    {
        requireLab($this->stage !== 'legacy' && Schema::hasTable('users'), 'upgrade_stage');
        // Interrupt an actual DDL statement. MariaDB may retain it after the exception.
        $ddlArmed = true;
        DB::listen(function ($event) use (&$ddlArmed) {
            if ($ddlArmed && preg_match('/^create table ["`]?tenants["`]?\s*\(/i', $event->sql)) {
                $ddlArmed = false;
                throw new RuntimeException('synthetic DDL interruption');
            }
        });
        try {
            Artisan::call('migrate', ['--force' => true]);
        } catch (Throwable $e) {
            if ($ddlArmed) throw $e;
        }
        requireLab(!$ddlArmed, 'ddl_not_interrupted');
        $partialDdl = Schema::hasTable('tenants');
        $this->command('migrate', ['--force' => true]);
        DB::table('tenants')->insert(['id' => self::TENANT, 'public_id' => self::PUBLIC_ID, 'name' => 'Synthetic legacy']);
        $options = ['--tenant' => self::PUBLIC_ID];
        $this->command('tenants:backfill-legacy', $options);
        requireLab(DB::table('clients')->whereNull('tenant_id')->count() === 2, 'dry_run_mutated');
        // A valid foreign key can still identify a client of the wrong loan.
        DB::table('payments')->where('id', 201)->update(['client_id' => 12]);
        $this->command('tenants:backfill-legacy', $options + ['--apply' => true], false);
        requireLab(DB::table('clients')->whereNotNull('tenant_id')->count() === 0, 'invalid_partial_write');
        DB::table('payments')->where('id', 201)->update(['client_id' => 11]);
        // Simulate a failure after the first write and prove the transaction rolls back.
        $armed = true;
        DB::listen(function ($event) use (&$armed) {
            if ($armed && preg_match('/^update ["`]?clients["`]? /i', $event->sql)) {
                $armed = false;
                throw new RuntimeException('synthetic interruption');
            }
        });
        $this->command('tenants:backfill-legacy', $options + ['--apply' => true], false);
        requireLab(!$armed && DB::table('clients')->whereNotNull('tenant_id')->count() === 0, 'backfill_rollback');
        $this->command('tenants:backfill-legacy', $options + ['--apply' => true]);
        $this->command('tenants:backfill-legacy', $options + ['--apply' => true]);
        $this->command('tenants:stage-assets', $options);
        $this->command('tenants:stage-assets', $options + ['--apply' => true]);
        $this->command('tenants:stage-assets', $options + ['--apply' => true]);
        // Infrastructure secrets remain in protected custody outside tenant settings.
        DB::table('settings')->whereIn('key', self::QUARANTINE)->delete();
        DB::table('sessions')->delete();
        DB::table('password_reset_tokens')->delete();
        DB::table('users')->where('id', '!=', 41)->update(['password' => null]);
        DB::table('users')->update(['remember_token' => null]);
        $profile = CoreProfile::fromResponse(['data' => [
            'caona_user_id' => '01J00000000000000000000041', 'display_name' => 'Synthetic owner',
            'email' => ['address' => 'user41@example.invalid', 'verified' => true],
            'account' => ['public_id' => '01J00000000000000000000042', 'type' => 'individual', 'status' => 'active'],
        ]]);
        $linker = app(LocalIdentityLinker::class);
        requireLab(!$linker->find($profile) && !$linker->link($profile, 'user41@example.invalid', 'incorrect'), 'implicit_link');
        $linked = $linker->link($profile, 'user41@example.invalid', 'synthetic-owner-proof');
        requireLab($linked && $linked->id === 41 && !$linker->link($profile, 'user41@example.invalid', 'synthetic-owner-proof'), 'identity_link');
        DB::table('tenant_memberships')->insert(['tenant_id' => self::TENANT, 'user_id' => 41, 'role' => 'owner', 'status' => 'active']);
        $this->command('migrate', ['--path' => 'database/tenancy-migrations', '--force' => true]);
        $this->command('migrate', ['--path' => 'database/tenancy-migrations', '--force' => true]);
        $this->verify();
        return ['ddl_interrupted_and_resumed' => true, 'ddl_table_persisted' => $partialDdl,
            'backfill_replayed' => true, 'inconsistency_rejected' => true, 'interruption_rolled_back' => true,
            'asset_staging_replayed' => true, 'identity_dual_proof' => true, 'ownership_enforced' => true,
            'ledger_reconciled' => true, 'discrepancy_detected' => true, 'isolated' => true, 'commercial_gate' => true];
    }

    private function verify(): void
    {
        foreach (self::OWNED as $table) {
            requireLab(!DB::table($table)->whereNull('tenant_id')->orWhere('tenant_id', '!=', self::TENANT)->exists(), 'ownership');
        }
        $links = [
            ['loans','client_id','clients'], ['loans','consolidated_into_loan_id','loans'],
            ['payments','client_id','clients'], ['payments','loan_id','loans'],
            ['loan_ledger_entries','loan_id','loans'], ['loan_ledger_entries','payment_id','payments'],
            ['loan_ledger_entries','triggered_by_payment_id','payments'], ['loan_refinances','client_id','clients'],
            ['loan_refinances','old_loan_id','loans'], ['loan_refinances','new_loan_id','loans'],
            ['loan_adjustments','loan_id','loans'], ['sms_notifications','client_id','clients'], ['sms_notifications','loan_id','loans'],
        ];
        foreach ($links as [$table, $field, $parent]) {
            requireLab(!DB::table($table.' as a')->leftJoin($parent.' as b', 'a.'.$field, '=', 'b.id')
                ->whereNotNull('a.'.$field)->where(function ($q) { $q->whereNull('b.id')->orWhereColumn('a.tenant_id', '!=', 'b.tenant_id'); })
                ->exists(), 'relation');
        }
        $this->verifyBalances();
        // A deliberately corrupted cache must be detected without changing the ledger.
        try {
            DB::transaction(function () {
                DB::table('loans')->where('id', 102)->update(['balance_total' => '1091.01']);
                $this->verifyBalances();
            });
            throw new RuntimeException('LAB_discrepancy_not_detected');
        } catch (RuntimeException $e) {
            requireLab($e->getMessage() === 'LAB_total_balance', 'discrepancy_check');
        }
        $this->verifyBalances();
        requireLab(DB::table('loan_adjustments')->where('id', 701)->value('opened_by') == 41, 'historical_actor');
        requireLab(DB::table('settings')->where('key', 'logo_path')->value('value') === '/cartera/archivos/legacy-logo.png', 'asset_route');
        requireLab(!DB::table('settings')->whereIn('key', self::QUARANTINE)->exists()
            && !DB::table('sessions')->exists() && !DB::table('password_reset_tokens')->exists(), 'legacy_secrets');
        DB::table('tenants')->insert(['id' => self::OTHER, 'public_id' => self::OTHER_ID, 'name' => 'Synthetic control']);
        $context = app(TenantContext::class);
        requireLab(Loan::count() === 0 && $context->run(self::OTHER, fn () => Loan::count()) === 0
            && $context->run(self::TENANT, fn () => Loan::count()) === 5, 'scope');
        requireLab($context->run(self::OTHER, fn () => Client::withTrashed()->count()) === 0, 'client_scope');
        $this->verifyConstraintsAndIsolation($context);
        $access = app(CommercialAccess::class);
        requireLab($access->decision(self::TENANT, false) === 'none', 'unpaid_access');
        try {
            $context->run(self::TENANT, fn () => $access->run(self::TENANT, fn () => null));
            throw new RuntimeException('LAB_unpaid_write');
        } catch (CommercialWriteDenied) {}
        TenantCommercialAccount::create(['tenant_id' => self::TENANT, 'owner_user_id' => 41,
            'environment' => 'sandbox', 'owner_revision' => 1,
            'core_account_id' => '01J00000000000000000000043', 'core_organization_id' => '01J00000000000000000000044', 'state' => 'unknown']);
        $mode = 'active';
        $key = str_repeat('synthetic-status-key-', 3);
        config(['caona.origin' => 'https://core.invalid', 'commercial.status_key' => $key]);
        Http::fake(function ($request) use (&$mode, $key) {
            requireLab($request->url() === 'https://core.invalid/api/v1/workspaces/presto/'.self::PUBLIC_ID.'/sandbox/status-service', 'core_endpoint');
            [$payload, $signature] = array_pad(explode('.', $request->header('X-Caona-Workspace-Status')[0] ?? ''), 2, '');
            requireLab(hash_equals(hash_hmac('sha256', $payload, $key), $signature), 'core_proof');
            if ($mode === 'unavailable') return Http::response([], 503);
            return Http::response(['data' => ['tenant' => self::PUBLIC_ID, 'owner' => '01J00000000000000000000041',
                'revision' => 1, 'environment' => 'sandbox', 'account_id' => '01J00000000000000000000043',
                'organization_id' => '01J00000000000000000000044', 'state' => $mode,
                'covered_until' => $mode === 'active' ? now()->addDay()->toIso8601String() : null,
                'coverage_started_at' => $mode === 'active' ? now()->subDay()->toIso8601String() : null,
                'verified_at' => now()->toIso8601String(), 'valid_until' => now()->addSeconds(20)->toIso8601String(),
                'operational_policy' => ['revision' => 1, 'state' => $mode]]]);
        });
        $tenant = Tenant::findOrFail(self::TENANT);
        $service = app(WorkspaceCommercialService::class);
        $service->refreshOperationalProjection($tenant);
        requireLab($access->decision(self::TENANT, false) === 'active' && $access->decision(self::OTHER, false) === 'none', 'commercial_scope');
        $mode = 'unavailable';
        $service->refreshOperationalProjection($tenant);
        requireLab($access->decision(self::TENANT, false) === 'core_unavailable', 'core_outage');
        $mode = 'active';
        $service->refreshOperationalProjection($tenant);
        requireLab($access->decision(self::TENANT, false) === 'active', 'core_recovery');
        $mode = 'blocked';
        $service->refreshOperationalProjection($tenant);
        requireLab($access->decision(self::TENANT, false) === 'blocked', 'security_block');
        if ($this->driver === 'sqlite') requireLab(!DB::select('PRAGMA foreign_key_check'), 'foreign_keys');
    }

    private function verifyBalances(): void
    {
        $loanFields = ['principal_outstanding', 'interest_accrued', 'fees_accrued', 'balance_total'];
        $ledgerFields = ['principal_delta', 'interest_delta', 'fees_delta'];
        foreach ($this->selectMoney(DB::table('loans')->select('id'), $loanFields)->cursor() as $loan) {
            $sums = array_fill_keys($ledgerFields, 0);
            $entries = $this->selectMoney(DB::table('loan_ledger_entries')->where('loan_id', $loan->id)->select('id'), $ledgerFields);
            foreach ($entries->cursor() as $entry) {
                foreach ($ledgerFields as $field) $sums[$field] = MinorUnits::sum($sums[$field], $this->minor($entry, $field));
            }
            foreach (array_combine(array_slice($loanFields, 0, 3), $ledgerFields) as $field => $delta) {
                requireLab($this->minor($loan, $field) === $sums[$delta], 'ledger_balance');
            }
            requireLab($this->minor($loan, 'balance_total') === MinorUnits::sum(...array_values($sums)), 'total_balance');
        }
        $paymentFields = ['amount', 'applied_principal', 'applied_interest', 'applied_fees'];
        foreach ($this->selectMoney(DB::table('payments')->select('id'), $paymentFields)->cursor() as $payment) {
            requireLab($this->minor($payment, 'amount') === MinorUnits::sum($this->minor($payment, 'applied_principal'),
                $this->minor($payment, 'applied_interest'), $this->minor($payment, 'applied_fees')), 'payment_split');
        }
    }

    private function verifyConstraintsAndIsolation(TenantContext $context): void
    {
        // Duplicate codes may exist across tenants. Roll back all control records afterwards.
        try {
            DB::transaction(function () use ($context) {
                $client = (array) DB::table('clients')->where('id', 11)->first();
                $client['id'] = 901;
                $client['tenant_id'] = self::OTHER;
                DB::table('clients')->insert($client);
                $loan = (array) DB::table('loans')->where('id', 102)->first();
                $loan['id'] = 902;
                $loan['tenant_id'] = self::OTHER;
                $loan['client_id'] = 901;
                DB::table('loans')->insert($loan);
                requireLab($context->run(self::OTHER, fn () => Loan::count()) === 1
                    && $context->run(self::TENANT, fn () => Loan::count()) === 5, 'cross_scope');
                $payment = (array) DB::table('payments')->where('id', 202)->first();
                unset($payment['id']);
                $payment['tenant_id'] = self::OTHER;
                try {
                    DB::table('payments')->insert($payment);
                    throw new RuntimeException('LAB_cross_payment_accepted');
                } catch (Illuminate\Database\QueryException $e) {
                    requireLab((string) $e->getCode() === '23000', 'cross_payment_error');
                }
                throw new RuntimeException('LAB_control_rollback');
            });
        } catch (RuntimeException $e) {
            requireLab($e->getMessage() === 'LAB_control_rollback', 'control_transaction');
        }
        requireLab($context->run(self::OTHER, fn () => Loan::count()) === 0, 'control_cleanup');
    }
}
