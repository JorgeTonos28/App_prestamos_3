<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private array $tables = ['clients', 'loans', 'payments', 'loan_ledger_entries', 'loan_refinances', 'loan_adjustments', 'sms_notifications', 'settings'];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            });
        }
        Schema::table('clients', function (Blueprint $table) {
            $table->unique(['tenant_id', 'national_id']);
            $table->unique(['tenant_id', 'client_code']);
        });
        Schema::table('loans', fn (Blueprint $table) => $table->unique(['tenant_id', 'code']));
        Schema::table('settings', fn (Blueprint $table) => $table->unique(['tenant_id', 'key']));
        Schema::table('clients', function (Blueprint $table) {
            $table->dropUnique(['national_id']);
            $table->dropUnique(['client_code']);
        });
        Schema::table('loans', fn (Blueprint $table) => $table->dropUnique(['code']));
        Schema::table('settings', fn (Blueprint $table) => $table->dropUnique(['key']));
    }

    public function down(): void
    {
        // Global uniqueness must be restored first. This fails safely if tenants share codes.
        Schema::table('clients', function (Blueprint $table) {
            $table->unique('national_id');
            $table->unique('client_code');
        });
        Schema::table('loans', fn (Blueprint $table) => $table->unique('code'));
        Schema::table('settings', fn (Blueprint $table) => $table->unique('key'));
        Schema::table('clients', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'national_id']);
            $table->dropUnique(['tenant_id', 'client_code']);
        });
        Schema::table('loans', fn (Blueprint $table) => $table->dropUnique(['tenant_id', 'code']));
        Schema::table('settings', fn (Blueprint $table) => $table->dropUnique(['tenant_id', 'key']));
        foreach (array_reverse($this->tables) as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('tenant_id'));
        }
    }
};
