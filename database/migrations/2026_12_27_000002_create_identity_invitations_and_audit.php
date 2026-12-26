<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('tenant_invitations')) {
            Schema::create('tenant_invitations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained();
                $table->string('email');
                $table->string('role', 20);
                $table->char('token_hash', 64)->unique();
                $table->string('status', 20)->default('pending');
                $table->foreignId('invited_by')->constrained('users');
                $table->foreignId('accepted_by')->nullable()->constrained('users');
                $table->timestamp('expires_at');
                $table->timestamp('responded_at')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'email', 'status']);
            });
        }
        if (!Schema::hasTable('identity_audit_events')) {
            Schema::create('identity_audit_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->nullable()->constrained();
                $table->foreignId('actor_user_id')->nullable()->constrained('users');
                $table->string('event', 60);
                $table->unsignedBigInteger('invitation_id')->nullable();
                $table->json('details')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['tenant_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_audit_events');
        Schema::dropIfExists('tenant_invitations');
    }
};