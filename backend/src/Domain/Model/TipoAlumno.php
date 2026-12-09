<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Student classification in UNEG undergraduate and postgraduate regulations.
 */
enum TipoAlumno: string
{
    case ASPIRANTE = 'aspirante';
    case REGULAR = 'regular';
    case ESPECIAL = 'especial';
    case LIBRE = 'libre';
    case OYENTE = 'oyente';
}
