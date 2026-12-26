<?php

namespace App\Http\Controllers;

use App\Models\SmsNotification;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LabsMobileWebhookController extends Controller
{
    public function delivery(Request $request): Response
    {
        $expectedToken = trim((string) config('services.labsmobile.webhook_token'));
        $providedToken = $request->query('token');
        abort_unless($expectedToken !== '' && is_string($providedToken) && hash_equals($expectedToken, $providedToken), 403);

        $validated = $request->validate([
            'subid' => ['required', 'string', 'max:255'],
            'acklevel' => ['nullable', 'string', 'max:30'],
            'status' => ['required', 'in:ok,ko'],
            'desc' => ['nullable', 'string', 'max:100'],
            'timestamp' => ['nullable', 'date'],
            'msisdn' => ['nullable', 'string', 'max:30'],
            'type' => ['nullable', 'string', 'max:20'],
        ]);

        // The sole unscoped lookup runs after provider authentication.
        $matches = SmsNotification::query()->withoutGlobalScope(\App\Tenancy\TenantScope::class)
            ->where('provider', 'labsmobile')->where('provider_subid', $validated['subid'])
            ->limit(2)->get(['id', 'tenant_id', 'provider_subid']);
        abort_if($matches->count() > 1, 409);
        $match = $matches->first();
        if (!$match) return response()->noContent();
        abort_unless(hash_equals((string) $match->provider_subid, $validated['subid']), 409);

        $apply = fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($match, $validated) {
            $notification = SmsNotification::query()->lockForUpdate()->findOrFail($match->id);
            abort_unless($notification->provider === 'labsmobile'
                && hash_equals((string) $notification->provider_subid, $validated['subid']), 409);
            return $this->process($notification, $validated);
        });
        if (config('tenancy.enabled')) {
            abort_unless($match->tenant_id && \App\Models\Tenant::whereKey($match->tenant_id)
                ->where('status', 'active')->exists(), 409);
            return app(\App\Tenancy\TenantContext::class)->run((int) $match->tenant_id, $apply);
        }
        return $apply();
    }

    private function process(SmsNotification $notification, array $validated): Response
    {
        if (!empty($validated['msisdn'])) {
            $digits = static fn ($value) => substr(preg_replace('/\D+/', '', (string) $value), -10);
            abort_unless($digits($validated['msisdn']) === $digits($notification->phone), 409);
        }
        $eventKey = $this->eventKey($validated);
        $currentDetails = is_array($notification->delivery_details) ? $notification->delivery_details : [];
        $events = is_array($currentDetails['events'] ?? null) ? $currentDetails['events'] : [];
        foreach ($events as $previous) {
            if (!is_array($previous)) continue;
            $original = array_intersect_key($previous, array_flip(['subid', 'acklevel', 'status', 'desc', 'timestamp', 'msisdn', 'type']));
            if (($previous['event_key'] ?? $this->eventKey($original)) === $eventKey) return response()->noContent();
        }

        $ackLevel = strtolower((string) ($validated['acklevel'] ?? ''));
        $description = strtoupper((string) ($validated['desc'] ?? ''));
        $failed = $validated['status'] === 'ko'
            || $ackLevel === 'error'
            || in_array($description, ['BLOCKED', 'EXPIRED', 'REJECTD', 'UNDELIV', 'UNKNOWN'], true);
        // An operator-level ACK only means that the carrier accepted and
        // validated the message. Only a handset ACK confirms the device
        // actually received it.
        $delivered = ! $failed
            && $validated['status'] === 'ok'
            && $ackLevel === 'handset';

        // Delivery callbacks may arrive more than once and not necessarily in a
        // useful order. Once delivered, never downgrade the local record.
        $nextStatus = $notification->status;
        if ($notification->status !== 'delivered') {
            $nextStatus = $failed ? 'failed' : ($delivered ? 'delivered' : 'accepted');
        }

        $event = [
            ...$validated,
            'event_key' => $eventKey,
            'diagnostic' => $this->diagnosticMessage($description, $ackLevel),
            'received_at' => now()->toIso8601String(),
        ];
        $events[] = $event;

        $notification->update([
            'ack_requested' => true,
            'status' => $nextStatus,
            'delivered_at' => $delivered
                ? $this->providerTimestamp($validated['timestamp'] ?? null)
                : $notification->delivered_at,
            'error_message' => $nextStatus === 'delivered' ? null : ($failed ? $this->diagnosticMessage($description, $ackLevel) : null),
            'delivery_details' => [
                ...$event,
                'events' => $events,
            ],
        ]);

        return response()->noContent();
    }

    private function eventKey(array $event): string
    {
        ksort($event);
        return hash('sha256', json_encode($event, JSON_THROW_ON_ERROR));
    }

    private function providerTimestamp(?string $timestamp): Carbon
    {
        return $timestamp
            ? Carbon::parse($timestamp, 'UTC')->setTimezone(config('app.timezone'))
            : now();
    }

    private function diagnosticMessage(string $description, string $ackLevel): string
    {
        if ($ackLevel === 'operator') {
            return 'El operador recibió y validó el mensaje, pero esta ruta no confirma que haya llegado al teléfono.';
        }

        return match ($description) {
            // LabsMobile documents DELIVRD, but its Dominican route also
            // reports DELIVERED for the same handset-level confirmation.
            'DELIVRD', 'DELIVERED' => 'Entregado y confirmado por el dispositivo del destinatario.',
            'BLOCKED' => 'Bloqueado por filtros de seguridad o antispam del operador/proveedor.',
            'EXPIRED' => 'El SMS expiró antes de que pudiera ser entregado al dispositivo.',
            'REJECTD' => 'El SMS fue rechazado por el operador o la red de destino.',
            'UNDELIV' => 'No entregable. Revisa el número, disponibilidad del dispositivo y cobertura del operador.',
            'UNKNOWN' => 'LabsMobile informó un error de entrega sin una causa más específica.',
            'READ' => 'El mensaje fue marcado como leído por el destinatario.',
            default => $description !== ''
                ? 'Estado reportado por LabsMobile: '.$description.'.'
                : 'LabsMobile todavía no ha reportado un diagnóstico final de entrega.',
        };
    }
}
