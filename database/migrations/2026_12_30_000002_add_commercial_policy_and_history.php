<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenant_commercial_accounts', function (Blueprint $table) {
            $table->string('policy_state', 24)->nullable();
            $table->timestamp('coverage_ended_at')->nullable();
            $table->timestamp('grace_until')->nullable();
            $table->timestamp('suspension_at')->nullable();
            $table->timestamp('history_guard_started_at', 6)->nullable();
            $table->timestamp('last_domain_write_at', 6)->nullable();
            $table->timestamp('reconciliation_required_at')->nullable();
            $table->timestamp('reconciliation_confirmed_at')->nullable();
        });
        Schema::create('tenant_history_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->timestamp('cutoff_at');
            $table->string('status', 24);
            $table->timestamp('created_at', 6);
            $table->unique(['tenant_id', 'cutoff_at']);
        });
        Schema::create('tenant_history_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('snapshot_id')->constrained('tenant_history_snapshots')->restrictOnDelete();
            $table->string('kind', 24);
            $table->unsignedBigInteger('original_id');
            $table->json('payload');
            $table->unique(['snapshot_id', 'kind', 'original_id'], 'history_item_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_history_items');
        Schema::dropIfExists('tenant_history_snapshots');
        Schema::table('tenant_commercial_accounts', function (Blueprint $table) {
            $table->dropColumn(['policy_state', 'coverage_ended_at', 'grace_until', 'suspension_at',
                'history_guard_started_at', 'last_domain_write_at', 'reconciliation_required_at', 'reconciliation_confirmed_at']);
        });
    }
};
