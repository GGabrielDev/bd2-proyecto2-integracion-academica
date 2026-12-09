<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Official UNEG enrollment statuses matching inscripciones.estado_inscripcion ENUM.
 */
enum EstadoInscripcion: string
{
    case INSCRITO = 'inscrito';
    case RETIRADO = 'retirado';
    case APROBADO = 'aprobado';
    case REPROBADO = 'reprobado';
    case ABANDONO = 'abandono';
    case OBSERVACION_OB = 'observacion_ob';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
