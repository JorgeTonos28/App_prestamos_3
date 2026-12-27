<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('tenant_invitations')) {
            Schema::create('tenant_invitations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->string('email');
                $table->string('role', 20);
                $table->char('token_hash', 64);
                $table->string('status', 20)->default('pending');
                $table->unsignedBigInteger('invited_by');
                $table->unsignedBigInteger('accepted_by')->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('responded_at')->nullable();
                $table->timestamps();
            });
        }
        TenantSchema::ensureUnique('tenant_invitations', ['token_hash']);
        if (!Schema::hasIndex('tenant_invitations', ['tenant_id', 'email', 'status'])) {
            Schema::table('tenant_invitations', fn (Blueprint $table) => $table->index(['tenant_id', 'email', 'status']));
        }
        TenantSchema::ensureForeign('tenant_invitations', ['tenant_id'], 'tenants', ['id'], 'invites_tenant_fk');
        TenantSchema::ensureForeign('tenant_invitations', ['invited_by'], 'users', ['id'], 'invites_inviter_fk');
        TenantSchema::ensureForeign('tenant_invitations', ['accepted_by'], 'users', ['id'], 'invites_acceptor_fk');

        if (!Schema::hasTable('identity_audit_events')) {
            Schema::create('identity_audit_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->nullable();
                $table->unsignedBigInteger('actor_user_id')->nullable();
                $table->string('event', 60);
                $table->unsignedBigInteger('invitation_id')->nullable();
                $table->json('details')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
        if (!Schema::hasIndex('identity_audit_events', ['tenant_id', 'created_at'])) {
            Schema::table('identity_audit_events', fn (Blueprint $table) => $table->index(['tenant_id', 'created_at']));
        }
        TenantSchema::ensureForeign('identity_audit_events', ['tenant_id'], 'tenants', ['id'], 'identity_audit_tenant_fk');
        TenantSchema::ensureForeign('identity_audit_events', ['actor_user_id'], 'users', ['id'], 'identity_audit_actor_fk');
    }

    public function down(): void
    {
        if ((Schema::hasTable('identity_audit_events') && DB::table('identity_audit_events')->exists())
            || (Schema::hasTable('tenant_invitations') && DB::table('tenant_invitations')->exists())) {
            throw new RuntimeException('Identity audit data exists. Reconcile it before reversing this migration.');
        }
        Schema::dropIfExists('identity_audit_events');
        Schema::dropIfExists('tenant_invitations');
    }
};