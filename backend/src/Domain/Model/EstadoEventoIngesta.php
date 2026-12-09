<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical ingestion event outcomes tracked in ingesta_eventos.estado.
 */
enum EstadoEventoIngesta: string
{
    case INTEGRADO = 'integrado';
    case ADVERTENCIA_ADAPTACION = 'advertencia_adaptacion';
    case ERROR_ADAPTACION = 'error_adaptacion';
    case DEPENDENCIA_FALTANTE = 'dependencia_faltante';
    case OMITIDO_PRECEDENCIA = 'omitido_precedencia';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
