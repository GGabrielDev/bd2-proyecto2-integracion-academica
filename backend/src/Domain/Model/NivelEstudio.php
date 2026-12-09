<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Study level in the UNEG destination schema.
 */
enum NivelEstudio: string
{
    case PREGRADO_TSU = 'pregrado_tsu';
    case PREGRADO_PROFESIONAL = 'pregrado_profesional';
    case POSTGRADO = 'postgrado';
}
