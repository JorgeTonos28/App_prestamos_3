<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_owner_transfers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('commercial_account_id')->constrained('tenant_commercial_accounts')->restrictOnDelete();
            $table->foreignId('from_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('base_revision');
            $table->string('state', 20);
            $table->string('blocker', 40)->nullable();
            $table->timestamps();
            $table->index(['commercial_account_id', 'state'], 'commercial_transfer_state_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_owner_transfers');
    }
};
