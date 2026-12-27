<?php

namespace App\Commercial;

use App\Models\CommercialEvent;

class CommercialAudit
{
    public function record(string $event, ?int $tenant = null, ?int $actor = null, array $details = []): void
    {
        $safe = array_intersect_key($details, array_flip(['state', 'reason', 'revision', 'offer_id', 'reference', 'target_user_id', 'request_id']));
        CommercialEvent::create(['event' => $event, 'tenant_id' => $tenant, 'actor_user_id' => $actor, 'details' => $safe]);
    }
}
