<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenant_commercial_accounts', function (Blueprint $table) {
            $table->unsignedBigInteger('core_owner_revision')->nullable();
        });
        Schema::table('commercial_checkout_attempts', function (Blueprint $table) {
            $table->unsignedBigInteger('owner_revision')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('commercial_checkout_attempts', fn (Blueprint $table) => $table->dropColumn('owner_revision'));
        Schema::table('tenant_commercial_accounts', fn (Blueprint $table) => $table->dropColumn('core_owner_revision'));
    }
};
