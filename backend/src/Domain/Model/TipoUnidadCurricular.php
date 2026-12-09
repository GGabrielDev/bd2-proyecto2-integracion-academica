<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Curricular unit type in the UNEG academic catalog.
 */
enum TipoUnidadCurricular: string
{
    case REGULAR = 'regular';
    case TALLER_DESARROLLO_HUMANO = 'taller_desarrollo_humano';
    case PROYECTO_INVESTIGACION = 'proyecto_investigacion';
}
