<?php

namespace App\Identity;

use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LocalIdentityLinker
{
    public function __construct(private IdentityAudit $audit) {}

    public function find(CoreProfile $profile): ?User
    {
        return User::where('caona_user_id', $profile->id)->first();
    }

    public function link(CoreProfile $profile, string $email, #[\SensitiveParameter] string $password): ?User
    {
        return $this->safely(function () use ($profile, $email, $password) {
            if (User::where('caona_user_id', $profile->id)->lockForUpdate()->first()) return null;
            $matches = User::whereRaw('LOWER(email) = ?', [Str::lower(trim($email))])->lockForUpdate()->get();
            $user = $matches->count() === 1 ? $matches->first() : null;
            if (!$user || $user->isFederated() || !is_string($user->password) || strlen($password) > 1024
                || !password_verify($password, $user->password)) return null;

            $user->forceFill(['caona_user_id' => $profile->id, 'identity_linked_at' => now(),
                'password' => null, 'remember_token' => null])->save();
            // Existing browser sessions cannot pass the federated session middleware after linking.
            $this->audit->record('identity.linked', $user->id, details: ['method' => 'dual_proof']);
            return $user;
        });
    }

    public function create(CoreProfile $profile): ?User
    {
        return $this->safely(function () use ($profile) {
            if (User::where('caona_user_id', $profile->id)->lockForUpdate()->exists()
                || User::whereRaw('LOWER(email) = ?', [$profile->email])->lockForUpdate()->exists()) return null;

            $user = new User;
            $user->forceFill(['name' => $profile->name, 'email' => $profile->email, 'email_verified_at' => now(),
                'password' => null, 'caona_user_id' => $profile->id, 'identity_linked_at' => now()])->save();
            $this->audit->record('identity.created', $user->id, details: ['method' => 'core']);
            return $user;
        });
    }
    private function safely(Closure $callback): ?User
    {
        try {
            return DB::transaction($callback, 3);
        } catch (UniqueConstraintViolationException) {
            // Concurrent linking or creation must never attach a different identity.
            return null;
        }
    }
}
