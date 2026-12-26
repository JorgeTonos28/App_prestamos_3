<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Separate DDL steps can be resumed after a MariaDB implicit commit.
        if (!Schema::hasTable('tenants')) {
            Schema::create('tenants', function (Blueprint $table) {
                $table->id();
                $table->ulid('public_id');
                $table->string('name');
                $table->string('status', 20)->default('active');
                $table->timestamps();
            });
        }
        TenantSchema::ensureUnique('tenants', ['public_id']);

        if (!Schema::hasTable('tenant_memberships')) {
            Schema::create('tenant_memberships', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('user_id');
                $table->string('role', 20);
                $table->string('status', 20)->default('active');
                $table->timestamps();
            });
        }
        TenantSchema::ensureUnique('tenant_memberships', ['tenant_id', 'user_id']);
        if (!Schema::hasIndex('tenant_memberships', ['user_id', 'status'])) {
            Schema::table('tenant_memberships', fn (Blueprint $b) => $b->index(['user_id', 'status']));
        }
        TenantSchema::ensureForeign('tenant_memberships', ['tenant_id'], 'tenants', ['id'], 'tenant_memberships_tenant_id_foreign');
        TenantSchema::ensureForeign('tenant_memberships', ['user_id'], 'users', ['id'], 'tenant_memberships_user_id_foreign');
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_memberships');
        Schema::dropIfExists('tenants');
    }
};