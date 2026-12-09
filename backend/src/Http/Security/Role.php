<?php

declare(strict_types=1);

namespace App\Http\Security;

/**
 * RBAC roles matching the UNEG usuarios.rol column.
 */
enum Role: string
{
    case CONSULTA = 'consulta';
    case OPERADOR_INTEGRACION = 'operador_integracion';
    case ADMIN = 'admin';
}
