<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Official UNEG regional campuses.
 */
enum SedeUneg: string
{
    case PUERTO_ORDAZ = 'Puerto Ordaz';
    case CIUDAD_BOLIVAR = 'Ciudad Bolívar';
    case GUASIPATI = 'Guasipati';
    case EL_CALLAO = 'El Callao';
}
