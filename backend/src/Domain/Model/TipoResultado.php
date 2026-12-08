<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Grade outcome types in the UNEG evaluation model.
 */
enum TipoResultado: string
{
    case NUMERICA = 'numerica';
    case OB = 'OB';
    case NP = 'NP';
    case A = 'A';
    case NA = 'NA';
}
