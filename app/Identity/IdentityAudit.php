<?php

namespace App\Identity;

use App\Models\IdentityAuditEvent;

class IdentityAudit
{
    public function record(string $event, ?int $actor = null, ?int $tenant = null, ?int $invitation = null, array $details = []): void
    {
        // Only fixed event names, identifiers, roles and methods belong in audit records.
        $safe = array_intersect_key($details, array_flip(['role', 'method', 'status', 'target_user_id']));
        IdentityAuditEvent::create([
            'event' => $event, 'actor_user_id' => $actor, 'tenant_id' => $tenant,
            'invitation_id' => $invitation, 'details' => $safe ?: null,
        ]);
    }
}