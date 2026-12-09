<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Approval status for a UNEG grade record.
 */
enum EstadoAprobacion: string
{
    case APROBADO = 'aprobado';
    case REPROBADO = 'reprobado';
    case OBSERVACION_OB = 'observacion_ob';
    case NO_PRESENTO = 'no_presento';
    case EN_CURSO = 'en_curso';
}
