<?php

namespace App\Identity;

use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\TenantMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TenantInvitations
{
    public const ROLES = ['admin', 'operator', 'reader'];

    public function __construct(private IdentityAudit $audit) {}

    public function create(int $tenantId, int $actorId, string $email, string $role): string
    {
        abort_unless(in_array($role, self::ROLES, true), 422);
        app(\App\Commercial\CommercialAccess::class)->assertWritable($tenantId);
        $email = Str::lower(trim($email));
        return DB::transaction(function () use ($tenantId, $actorId, $email, $role) {
            $this->lockOwner($tenantId, $actorId);
            app(\App\Commercial\CommercialAccess::class)->assertWritable($tenantId);
            $this->expire($tenantId);
            abort_if(TenantInvitation::where('tenant_id', $tenantId)->where('email', $email)->where('status', 'pending')->exists(), 409, 'Ya existe una invitaciÃ³n pendiente.');
            $token = bin2hex(random_bytes(32));
            $invitation = TenantInvitation::create([
                'tenant_id' => $tenantId, 'email' => $email, 'role' => $role,
                'token_hash' => hash('sha256', $token), 'status' => 'pending',
                'invited_by' => $actorId, 'expires_at' => now()->addHours((int) config('caona.invitation_ttl_hours', 48)),
            ]);
            $this->audit->record('invitation.created', $actorId, $tenantId, $invitation->id, ['role' => $role]);
            return $token;
        }, 3);
    }

    public function review(#[\SensitiveParameter] string $token, CoreProfile $profile): ?array
    {
        return $this->withInvitation($token, $profile, function (TenantInvitation $invitation, Tenant $tenant) {
            return ['tenant' => $tenant->name, 'role' => $invitation->role, 'expires_at' => $invitation->expires_at->toIso8601String()];
        });
    }

    public function respond(#[\SensitiveParameter] string $token, CoreProfile $profile, int $userId, bool $accept): ?int
    {
        return $this->withInvitation($token, $profile, function (TenantInvitation $invitation, Tenant $tenant) use ($userId, $accept, $profile) {
            // The controller supplies the currently revalidated local user.
            $user = \App\Models\User::whereKey($userId)->where('caona_user_id', $profile->id)->first();
            if (!$user || !$user->isFederated()) return null;
            if ($accept) {
                app(\App\Commercial\CommercialAccess::class)->assertWritable((int) $tenant->id);
                $membership = TenantMembership::where('tenant_id', $tenant->id)->where('user_id', $userId)->lockForUpdate()->first();
                if ($membership && ($membership->status === 'active'
                    || !$membership->updated_at || !$invitation->created_at
                    || $invitation->created_at->lessThanOrEqualTo($membership->updated_at))) return null;
                TenantMembership::updateOrCreate(['tenant_id' => $tenant->id, 'user_id' => $userId],
                    ['role' => $invitation->role, 'status' => 'active']);
            }
            $invitation->forceFill(['status' => $accept ? 'accepted' : 'rejected', 'accepted_by' => $accept ? $userId : null,
                'responded_at' => now()])->save();
            $this->audit->record($accept ? 'invitation.accepted' : 'invitation.rejected',
                $userId, $tenant->id, $invitation->id, ['role' => $invitation->role]);
            return (int) $tenant->id;
        }, true);
    }

    public function revoke(int $tenantId, int $actorId, int $invitationId): bool
    {
        return DB::transaction(function () use ($tenantId, $actorId, $invitationId) {
            $this->lockOwner($tenantId, $actorId);
            $this->expire($tenantId);
            $invitation = TenantInvitation::where('tenant_id', $tenantId)->whereKey($invitationId)->lockForUpdate()->firstOrFail();
            if ($invitation->status !== 'pending') return false;
            $invitation->forceFill(['status' => 'revoked', 'responded_at' => now()])->save();
            $this->audit->record('invitation.revoked', $actorId, $tenantId, $invitation->id);
            return true;
        }, 3);
    }

    public function listing(int $tenantId, int $actorId)
    {
        return DB::transaction(function () use ($tenantId, $actorId) {
            $this->lockOwner($tenantId, $actorId);
            return TenantInvitation::where('tenant_id', $tenantId)->latest('id')->limit(100)->get([
                'id', 'email', 'role', 'status', 'expires_at',
            ])->map(function (TenantInvitation $invitation) {
                if ($invitation->status === 'pending' && $invitation->expires_at->lessThanOrEqualTo(now())) {
                    $invitation->status = 'expired';
                }
                return $invitation;
            });
        }, 3);
    }

    private function withInvitation(#[\SensitiveParameter] string $token, CoreProfile $profile, callable $callback, bool $mutating = false): mixed
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
        $hash = hash('sha256', $token);
        $tenantId = TenantInvitation::where('token_hash', $hash)->value('tenant_id');
        if (!$tenantId) return null;
        return DB::transaction(function () use ($tenantId, $hash, $profile, $callback, $mutating) {
            $tenant = Tenant::whereKey($tenantId)->lockForUpdate()->first();
            if (!$tenant || $tenant->status !== 'active') return null;
            if ($mutating) $this->expire($tenantId);
            $invitation = TenantInvitation::where('tenant_id', $tenantId)->where('token_hash', $hash)->lockForUpdate()->first();
            if (!$invitation || $invitation->status !== 'pending' || $invitation->expires_at->lessThanOrEqualTo(now()) || !hash_equals($invitation->email, $profile->email)
                || !in_array($invitation->role, self::ROLES, true)) return null;
            return $callback($invitation, $tenant);
        }, 3);
    }

    public function expireAll(): void
    {
        $ids = TenantInvitation::where('status', 'pending')->where('expires_at', '<=', now())->distinct()->pluck('tenant_id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                if (Tenant::whereKey($id)->lockForUpdate()->first()) $this->expire((int) $id);
            }, 3);
        }
    }

    private function lockOwner(int $tenantId, int $actorId): void
    {
        $tenant = Tenant::whereKey($tenantId)->lockForUpdate()->firstOrFail();
        abort_unless($tenant->status === 'active' && TenantMembership::where('tenant_id', $tenantId)
            ->where('user_id', $actorId)->where('role', 'owner')->where('status', 'active')->exists(), 403);
    }

    private function expire(int $tenantId): void
    {
        $expired = TenantInvitation::where('tenant_id', $tenantId)->where('status', 'pending')
            ->where('expires_at', '<=', now())->lockForUpdate()->get();
        foreach ($expired as $invitation) {
            $invitation->forceFill(['status' => 'expired', 'responded_at' => now()])->save();
            $this->audit->record('invitation.expired', null, $tenantId, $invitation->id);
        }
    }
}