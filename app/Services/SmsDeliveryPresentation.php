<?php

namespace App\Services;

class SmsDeliveryPresentation
{
    public static function values(?string $status, array $details): array
    {
        $level = is_string($details['acklevel'] ?? null) ? strtolower($details['acklevel']) : '';
        $level = in_array($level, ['operator', 'handset', 'error'], true) ? $level : null;
        $code = is_string($details['desc'] ?? null) ? strtoupper($details['desc']) : '';
        $code = in_array($code, ['DELIVRD', 'DELIVERED', 'BLOCKED', 'EXPIRED', 'REJECTD', 'UNDELIV', 'UNKNOWN', 'READ'], true) ? $code : null;

        // Historical provider responses and errors may contain infrastructure data.
        $diagnostic = match (true) {
            $status === 'delivered' => 'Entrega confirmada por el dispositivo.',
            $status === 'unknown' => 'Entrega sin confirmar. Revisa el proveedor antes de reenviar.',
            $level === 'operator' => 'El operador recibió el mensaje sin confirmar la entrega al teléfono.',
            default => match ($code) {
                'DELIVRD', 'DELIVERED' => 'Entregado y confirmado por el dispositivo.',
                'BLOCKED' => 'Bloqueado por el operador o proveedor.',
                'EXPIRED' => 'El mensaje expiró antes de su entrega.',
                'REJECTD' => 'El operador rechazó el mensaje.',
                'UNDELIV' => 'No entregable. Revisa el número y la cobertura.',
                'UNKNOWN' => 'El proveedor informó un error sin causa específica.',
                'READ' => 'El destinatario marcó el mensaje como leído.',
                default => match ($status) {
                    'unknown' => 'Entrega sin confirmar. Revisa el proveedor antes de reenviar.',
                    'failed' => 'No se pudo completar la entrega.',
                    'delivered' => 'Entrega confirmada.',
                    default => null,
                },
            },
        };

        return ['delivery_ack_level' => $level, 'delivery_code' => $code, 'delivery_diagnostic' => $diagnostic];
    }
}