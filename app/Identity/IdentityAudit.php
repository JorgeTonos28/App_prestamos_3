<?php

namespace App\Identity;

use App\Models\IdentityAuditEvent;

class IdentityAudit
{
    public function record(string $event, ?int $actor = null, ?int $tenant = null, ?int $invitation = null, array $details = []): void
    {
        // Only fixed event names, identifiers, roles and methods belong in audit records.
        $safe = [];
        if (in_array($details['role'] ?? null, ['owner', 'admin', 'operator', 'reader'], true)) $safe['role'] = $details['role'];
        if (in_array($details['status'] ?? null, ['active', 'revoked'], true)) $safe['status'] = $details['status'];
        if (in_array($details['method'] ?? null, ['dual_proof', 'core', 'local_only', 'revocation_acknowledged',
            'revocation_failed', 'revocation_unknown'], true)) $safe['method'] = $details['method'];
        if (isset($details['target_user_id']) && is_int($details['target_user_id'])) $safe['target_user_id'] = $details['target_user_id'];
        IdentityAuditEvent::create([
            'event' => $event, 'actor_user_id' => $actor, 'tenant_id' => $tenant,
            'invitation_id' => $invitation, 'details' => $safe ?: null,
        ]);
    }
}
