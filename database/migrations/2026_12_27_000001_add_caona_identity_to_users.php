<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'caona_user_id')) {
            Schema::table('users', fn (Blueprint $table) => $table->ulid('caona_user_id')->nullable());
        }
        if (DB::table('users')->select('caona_user_id')->whereNotNull('caona_user_id')->groupBy('caona_user_id')
            ->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate Caona identities require reconciliation.');
        }
        TenantSchema::ensureUnique('users', ['caona_user_id']);
        if (!Schema::hasColumn('users', 'identity_linked_at')) {
            Schema::table('users', fn (Blueprint $table) => $table->timestamp('identity_linked_at')->nullable());
        }
        if (!TenantSchema::nullable('users', 'password')) {
            Schema::table('users', fn (Blueprint $table) => $table->string('password')->nullable()->change());
        }
    }

    public function down(): void
    {
        if (DB::table('users')->whereNull('password')->exists() || DB::table('users')->whereNotNull('caona_user_id')->exists()) {
            throw new RuntimeException('Federated identities exist. Reconcile identities before reversing this migration.');
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['caona_user_id']);
            $table->dropColumn(['caona_user_id', 'identity_linked_at']);
            $table->string('password')->nullable(false)->change();
        });
    }
};