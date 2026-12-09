<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Source grading scales supported by the UNEG adaptation layer.
 */
enum EscalaOrigen: string
{
    case ESCALA_0_20 = '0-20';
    case ESCALA_0_100 = '0-100';
    case ESCALA_1_10 = '1-10';
    case CUALITATIVA_TALLER = 'cualitativa_taller';
    case OBSERVACION = 'observacion';
}
