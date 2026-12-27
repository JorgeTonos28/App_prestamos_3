<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('identity_session_revocations')) return;
        Schema::create('identity_session_revocations', function (Blueprint $table) {
            $table->char('token_hash', 64)->primary();
            $table->unsignedBigInteger('expires_at')->index();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('identity_session_revocations')
            && DB::table('identity_session_revocations')->where('expires_at', '>', now()->timestamp)->exists()) {
            throw new RuntimeException('Active session revocations must expire before rollback.');
        }
        Schema::dropIfExists('identity_session_revocations');
    }
};
