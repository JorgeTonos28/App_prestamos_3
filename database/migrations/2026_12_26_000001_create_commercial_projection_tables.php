<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('tenant_commercial_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->string('environment', 12);
            $table->unsignedBigInteger('owner_revision')->default(1);
            $table->ulid('core_account_id')->nullable();
            $table->ulid('core_organization_id')->nullable();
            $table->string('state', 24)->default('unknown');
            $table->timestamp('covered_until')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->string('last_error', 40)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'environment'], 'tenant_commercial_environment');
            $table->unique(['environment', 'core_account_id'], 'commercial_core_account');
        });
        Schema::create('commercial_checkout_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commercial_account_id')->constrained('tenant_commercial_accounts')->restrictOnDelete();
            $table->ulid('offer_id');
            $table->uuid('idempotency_key')->unique();
            $table->string('state', 24)->default('created');
            $table->timestamps();
            $table->index(['commercial_account_id', 'state'], 'commercial_attempt_state');
        });
        Schema::create('platform_operators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->boolean('active')->default(false);
            $table->string('authorization_ref', 120);
            $table->timestamps();
        });
        Schema::create('commercial_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('event', 48);
            $table->json('details')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_events');
        Schema::dropIfExists('platform_operators');
        Schema::dropIfExists('commercial_checkout_attempts');
        Schema::dropIfExists('tenant_commercial_accounts');
    }
};
