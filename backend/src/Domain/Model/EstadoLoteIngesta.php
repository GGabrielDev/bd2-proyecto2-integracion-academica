<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical batch statuses tracked in ingesta_lotes.estado_lote.
 */
enum EstadoLoteIngesta: string
{
    case COMPLETADO = 'completado';
    case COMPLETADO_CON_ADVERTENCIAS = 'completado_con_advertencias';
    case PARCIAL_CON_ERRORES = 'parcial_con_errores';
    case FALLIDO = 'fallido';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
