<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private array $tables = ['clients', 'loans', 'payments', 'loan_ledger_entries', 'loan_refinances', 'loan_adjustments', 'sms_notifications', 'settings'];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            if (DB::table($table)->whereNull('tenant_id')->exists()) {
                throw new RuntimeException('Complete and verify the legacy backfill before requiring tenant ownership.');
            }
        }
        // MariaDB DDL commits implicitly. Skip completed steps on a retry.
        foreach ($this->tables as $table) {
            if (TenantSchema::nullable($table, 'tenant_id')) {
                Schema::table($table, fn (Blueprint $b) => $b->unsignedBigInteger('tenant_id')->nullable(false)->change());
            }
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            if (!TenantSchema::nullable($table, 'tenant_id')) {
                Schema::table($table, fn (Blueprint $b) => $b->unsignedBigInteger('tenant_id')->nullable()->change());
            }
        }
    }
};