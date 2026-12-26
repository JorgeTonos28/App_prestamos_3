<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private array $tables = ['clients', 'loans', 'payments', 'loan_ledger_entries', 'loan_refinances', 'loan_adjustments', 'sms_notifications', 'settings'];
    private array $unique = [
        'clients' => [['national_id'], ['client_code']],
        'loans' => [['code']],
        'settings' => [['key']],
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            if (!Schema::hasColumn($table, 'tenant_id')) {
                Schema::table($table, fn (Blueprint $b) => $b->unsignedBigInteger('tenant_id')->nullable());
            }
            TenantSchema::ensureForeign($table, ['tenant_id'], 'tenants', ['id'], $table.'_tenant_id_foreign');
        }
        foreach ($this->unique as $table => $sets) {
            foreach ($sets as $columns) {
                TenantSchema::ensureUnique($table, ['tenant_id', ...$columns]);
                if (Schema::hasIndex($table, $columns, 'unique')) {
                    Schema::table($table, fn (Blueprint $b) => $b->dropUnique($columns));
                }
            }
        }
    }

    public function down(): void
    {
        // Restore global uniqueness first. Duplicate codes must be reconciled before rollback.
        foreach ($this->unique as $table => $sets) {
            foreach ($sets as $columns) TenantSchema::ensureUnique($table, $columns);
        }
        foreach ($this->unique as $table => $sets) {
            foreach ($sets as $columns) {
                $scoped = ['tenant_id', ...$columns];
                if (Schema::hasIndex($table, $scoped, 'unique')) {
                    Schema::table($table, fn (Blueprint $b) => $b->dropUnique($scoped));
                }
            }
        }
        foreach (array_reverse($this->tables) as $table) {
            if (Schema::hasColumn($table, 'tenant_id')) {
                Schema::table($table, fn (Blueprint $b) => $b->dropConstrainedForeignId('tenant_id'));
            }
        }
    }
};