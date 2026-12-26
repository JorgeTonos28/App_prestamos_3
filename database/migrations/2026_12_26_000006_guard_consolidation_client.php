<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // This also checks legacy rows whose tenant has not yet been assigned.
        if (DB::table('loans as l')->join('loans as target', 'l.consolidated_into_loan_id', '=', 'target.id')
            ->whereColumn('l.client_id', '!=', 'target.client_id')->exists()) {
            throw new RuntimeException('Consolidated loans must belong to the same client.');
        }
        TenantSchema::ensureUnique('loans', ['tenant_id', 'id', 'client_id']);
        TenantSchema::ensureForeign('loans', ['tenant_id', 'consolidated_into_loan_id', 'client_id'],
            'loans', ['tenant_id', 'id', 'client_id'], 't1_consolidation_client');
    }

    public function down(): void
    {
        Schema::table('loans', fn (Blueprint $b) => $b->dropForeign('t1_consolidation_client'));
    }
};