<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private array $indexes = [
        'clients' => [['tenant_id', 'id']],
        'loans' => [['tenant_id', 'id'], ['tenant_id', 'id', 'client_id']],
        'payments' => [['tenant_id', 'id', 'loan_id']],
    ];
    private array $links = [
        ['loans', ['tenant_id', 'client_id'], 'clients', ['tenant_id', 'id'], 't1_loan_client'],
        ['loans', ['tenant_id', 'consolidated_into_loan_id'], 'loans', ['tenant_id', 'id'], 't1_loan_consolidation'],
        ['payments', ['tenant_id', 'loan_id', 'client_id'], 'loans', ['tenant_id', 'id', 'client_id'], 't1_payment_loan'],
        ['loan_ledger_entries', ['tenant_id', 'loan_id'], 'loans', ['tenant_id', 'id'], 't1_ledger_loan'],
        ['loan_ledger_entries', ['tenant_id', 'payment_id', 'loan_id'], 'payments', ['tenant_id', 'id', 'loan_id'], 't1_ledger_payment'],
        ['loan_ledger_entries', ['tenant_id', 'triggered_by_payment_id', 'loan_id'], 'payments', ['tenant_id', 'id', 'loan_id'], 't1_ledger_trigger'],
        ['loan_refinances', ['tenant_id', 'old_loan_id', 'client_id'], 'loans', ['tenant_id', 'id', 'client_id'], 't1_refinance_old'],
        ['loan_refinances', ['tenant_id', 'new_loan_id', 'client_id'], 'loans', ['tenant_id', 'id', 'client_id'], 't1_refinance_new'],
        ['loan_adjustments', ['tenant_id', 'loan_id'], 'loans', ['tenant_id', 'id'], 't1_adjustment_loan'],
        ['sms_notifications', ['tenant_id', 'client_id'], 'clients', ['tenant_id', 'id'], 't1_sms_client'],
        ['sms_notifications', ['tenant_id', 'loan_id', 'client_id'], 'loans', ['tenant_id', 'id', 'client_id'], 't1_sms_loan'],
    ];

    public function up(): void
    {
        // SQL composite foreign keys permit a row when any component is null.
        // Validate all complete references before any implicitly committing DDL.
        foreach ($this->links as [$table, $columns, $parent, $references, $name]) {
            $query = DB::table($table.' as c')->leftJoin($parent.' as p', function ($join) use ($columns, $references) {
                foreach ($columns as $i => $column) $join->on('c.'.$column, '=', 'p.'.$references[$i]);
            })->whereNull('p.id');
            foreach ($columns as $column) $query->whereNotNull('c.'.$column);
            if ($query->exists()) throw new RuntimeException('Inconsistent tenant reference: '.$name);
        }
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $index) TenantSchema::ensureUnique($table, $index);
        }
        foreach ($this->links as [$table, $columns, $parent, $references, $name]) {
            TenantSchema::ensureForeign($table, $columns, $parent, $references, $name);
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->links) as [$table, $columns, $parent, $references, $name]) {
            Schema::table($table, fn (Blueprint $b) => $b->dropForeign($name));
        }
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $index) Schema::table($table, fn (Blueprint $b) => $b->dropUnique($index));
        }
    }
};