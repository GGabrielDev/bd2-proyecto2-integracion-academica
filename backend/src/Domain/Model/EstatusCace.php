<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Official UNEG/CACE academic status values for students.
 */
enum EstatusCace: string
{
    case ACTIVO = 'activo';
    case INACTIVO = 'inactivo';
    case NO_INSCRITO = 'no_inscrito';
    case REGIMEN_CONDICIONAL = 'regimen_condicional';
    case RETIRO_TEMPORAL = 'retiro_temporal';
    case SUSPENSION_TEMPORAL = 'suspension_temporal';
    case RETIRO_DEFINITIVO = 'retiro_definitivo';
    case SUSPENSION_DEFINITIVA = 'suspension_definitiva';
    case EGRESADO = 'egresado';
    case EXPULSADO = 'expulsado';
}
