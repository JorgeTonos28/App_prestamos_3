<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_commercial_accounts', function (Blueprint $table) {
            $table->timestamp('accrual_suspended_at')->nullable();
            $table->timestamp('accrual_resume_requested_at')->nullable();
            $table->unsignedBigInteger('accrual_resume_cursor')->default(0);
            $table->timestamp('accrual_resumed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_commercial_accounts', function (Blueprint $table) {
            $table->dropColumn(['accrual_suspended_at', 'accrual_resume_requested_at', 'accrual_resume_cursor', 'accrual_resumed_at']);
        });
    }
};
