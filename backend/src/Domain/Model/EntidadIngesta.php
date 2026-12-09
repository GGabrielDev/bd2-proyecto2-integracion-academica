<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical entity types tracked in ingesta_eventos.
 */
enum EntidadIngesta: string
{
    case ESTUDIANTE = 'estudiante';
    case BENEFICIO_SOCIOECONOMICO = 'beneficio_socioeconomico';
    case ASIGNATURA = 'asignatura';
    case PERIODO = 'periodo';
    case INSCRIPCION = 'inscripcion';
    case CALIFICACION = 'calificacion';
    case ACTA_XML = 'acta_xml';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
