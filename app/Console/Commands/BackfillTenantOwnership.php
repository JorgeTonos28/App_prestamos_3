<?php
namespace App\Console\Commands;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillTenantOwnership extends Command
{
    protected $signature = 'tenants:backfill-legacy {--tenant= : Public ID of the verified legacy tenant} {--apply : Apply after validation}';
    protected $description = 'Validate and assign a single legacy portfolio to its verified tenant';
    private array $tables = ['clients','loans','payments','loan_ledger_entries','loan_refinances','loan_adjustments','sms_notifications','settings'];

    public function handle(): int
    {
        $tenant = Tenant::where('public_id', $this->option('tenant'))->first();
        if (!$tenant) { $this->error('Verified tenant required.'); return self::FAILURE; }
        $work = function () use ($tenant) {
            foreach ($this->tables as $table) {
                if (DB::table($table)->whereNotNull('tenant_id')->where('tenant_id','!=',$tenant->id)->exists()) {
                    throw new \LogicException('Multiple assigned tenants; manual reconciliation required.');
                }
                $this->line($table.': '.DB::table($table)->whereNull('tenant_id')->count().' unassigned');
            }
            foreach (['clients' => ['national_id', 'client_code'], 'loans' => ['code'], 'settings' => ['key']] as $table => $columns) {
                foreach ($columns as $column) {
                    if (DB::table($table)->whereNotNull($column)->groupBy($column)->havingRaw('COUNT(*) > 1')->exists()) {
                        throw new \LogicException('Duplicate legacy key: '.$table.'.'.$column);
                    }
                }
            }
            $links = [
                ['loans','client_id','clients'], ['loans','consolidated_into_loan_id','loans'],
                ['payments','loan_id','loans'], ['payments','client_id','clients'],
                ['loan_ledger_entries','loan_id','loans'], ['loan_ledger_entries','payment_id','payments'],
                ['loan_ledger_entries','triggered_by_payment_id','payments'], ['loan_refinances','old_loan_id','loans'],
                ['loan_refinances','new_loan_id','loans'], ['loan_refinances','client_id','clients'],
                ['loan_adjustments','loan_id','loans'], ['sms_notifications','client_id','clients'], ['sms_notifications','loan_id','loans']
            ];
            foreach ($links as [$table,$field,$parent]) {
                if (DB::table($table.' as a')->leftJoin($parent.' as b','a.'.$field,'=','b.id')
                    ->whereNotNull('a.'.$field)->whereNull('b.id')->exists()) {
                    throw new \LogicException('Orphan: '.$table.'.'.$field);
                }
            }
            if (DB::table('payments as p')->join('loans as l','p.loan_id','=','l.id')->whereColumn('p.client_id','!=','l.client_id')->exists()) {
                throw new \LogicException('Payment client mismatch.');
            }
            foreach (['old_loan_id','new_loan_id'] as $field) {
                if (DB::table('loan_refinances as r')->join('loans as l','r.'.$field,'=','l.id')->whereColumn('r.client_id','!=','l.client_id')->exists()) {
                    throw new \LogicException('Refinance client mismatch.');
                }
            }
            foreach (['payment_id', 'triggered_by_payment_id'] as $field) {
                if (DB::table('loan_ledger_entries as e')->join('payments as p', 'e.'.$field, '=', 'p.id')
                    ->whereColumn('e.loan_id', '!=', 'p.loan_id')->exists()) {
                    throw new \LogicException('Ledger payment does not belong to its loan.');
                }
            }
            if (DB::table('sms_notifications as s')->join('loans as l', 's.loan_id', '=', 'l.id')
                ->whereColumn('s.client_id', '!=', 'l.client_id')->exists()) {
                throw new \LogicException('SMS client does not belong to its loan.');
            }
            if (DB::table('loans as l')->join('loans as target', 'l.consolidated_into_loan_id', '=', 'target.id')
                ->whereColumn('l.client_id', '!=', 'target.client_id')->exists()) {
                throw new \LogicException('Consolidation client mismatch.');
            }
            // Check consolidation cycles during simulation, before any assignment.
            $targets = DB::table('loans')->whereNotNull('consolidated_into_loan_id')
                ->pluck('consolidated_into_loan_id', 'id')->all();
            $visited = [];
            foreach (array_keys($targets) as $start) {
                $path = [];
                $node = $start;
                while (isset($targets[$node]) && !isset($visited[$node])) {
                    if (isset($path[$node])) throw new \LogicException('Cyclic loan consolidation.');
                    $path[$node] = true;
                    $node = $targets[$node];
                }
                $visited += $path;
            }
            if ($this->option('apply')) {
                foreach ($this->tables as $table) {
                    if ($table !== 'loans') {
                        DB::table($table)->whereNull('tenant_id')->update(['tenant_id'=>$tenant->id]);
                        continue;
                    }
                    // Consolidations may point forward. Assign target loans first.
                    while (DB::table('loans')->whereNull('tenant_id')->exists()) {
                        $ids = DB::table('loans as l')->leftJoin('loans as target', 'l.consolidated_into_loan_id', '=', 'target.id')
                            ->whereNull('l.tenant_id')->where(function ($q) use ($tenant) {
                                $q->whereNull('l.consolidated_into_loan_id')->orWhere('target.tenant_id', $tenant->id);
                            })->limit(500)->pluck('l.id');
                        if ($ids->isEmpty()) throw new \LogicException('Cyclic or unresolved loan consolidation.');
                        DB::table('loans')->whereIn('id', $ids)->whereNull('tenant_id')->update(['tenant_id'=>$tenant->id]);
                    }
                }
            }
        };
        try {
            if ($this->option('apply')) DB::transaction($work);
            else $work();
        } catch (\LogicException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('Backfill failed. Verify transaction outcome before retrying.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
