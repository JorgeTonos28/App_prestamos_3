<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;

class LocalSessionRevocations
{
    public function contains(#[\SensitiveParameter] string $token): bool
    {
        return DB::table('identity_session_revocations')->where('token_hash', hash('sha256', $token))->exists();
    }

    public function revoke(#[\SensitiveParameter] string $token, int $expiresAt): void
    {
        DB::table('identity_session_revocations')->upsert([
            ['token_hash' => hash('sha256', $token), 'expires_at' => $expiresAt],
        ], ['token_hash'], ['expires_at']);
    }

    public function prune(): int
    {
        return DB::table('identity_session_revocations')->where('expires_at', '<=', now()->timestamp)->delete();
    }
}
