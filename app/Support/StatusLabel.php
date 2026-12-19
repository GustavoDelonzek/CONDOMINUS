<?php

namespace App\Support;

/**
 * Status shown to the resident, in Portuguese (#34).
 */
final class StatusLabel
{
    private const OCCURRENCE = [
        'open' => 'Aberta',
        'in_progress' => 'Em andamento',
        'resolved' => 'Resolvida',
        'closed' => 'Encerrada',
    ];

    private const RESERVATION = [
        'pending' => 'Aguardando aprovação',
        'confirmed' => 'Confirmada',
        'canceled' => 'Cancelada',
        'cancelled' => 'Cancelada',
        'completed' => 'Concluída',
        'denied' => 'Recusada',
        'rejected' => 'Recusada',
        'expired' => 'Expirada',
        'blocked' => 'Bloqueada',
    ];

    public static function occurrence(?string $status): string
    {
        return self::OCCURRENCE[$status] ?? (string) $status;
    }

    public static function reservation(?string $status): string
    {
        return self::RESERVATION[$status] ?? (string) $status;
    }
}
