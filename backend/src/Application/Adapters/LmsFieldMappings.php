<?php

declare(strict_types=1);

namespace App\Application\Adapters;

use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\TipoResultado;

/**
 * Shared external-to-canonical UNEG lookup tables for LMS JSON and XML adapters.
 */
final class LmsFieldMappings
{
    public const array SCALE_MAP = [
        '0-20' => EscalaOrigen::ESCALA_0_20->value,
        '0-100' => EscalaOrigen::ESCALA_0_100->value,
        '1-10' => EscalaOrigen::ESCALA_1_10->value,
        'qualitative' => EscalaOrigen::CUALITATIVA_TALLER->value,
        'cualitativa_taller' => EscalaOrigen::CUALITATIVA_TALLER->value,
        'observation' => EscalaOrigen::OBSERVACION->value,
        'observacion' => EscalaOrigen::OBSERVACION->value,
    ];

    public const array RESULT_KIND_MAP = [
        'numeric' => TipoResultado::NUMERICA->value,
        'numerica' => TipoResultado::NUMERICA->value,
        'OB' => TipoResultado::OB->value,
        'NP' => TipoResultado::NP->value,
        'A' => TipoResultado::A->value,
        'NA' => TipoResultado::NA->value,
    ];

    public const array EVAL_MODE_MAP = [
        'in_person' => 'presencial',
        'presencial' => 'presencial',
        'tutorial' => 'tutorial',
        'distance' => 'distancia',
        'online' => 'distancia',
        'distancia' => 'distancia',
        'extraordinary' => 'extraordinaria',
        'extraordinaria' => 'extraordinaria',
    ];

    public const array MOMENT_MAP = [
        'initial' => 'inicial',
        'inicial' => 'inicial',
        'process' => 'procesos',
        'procesos' => 'procesos',
        'integrative' => 'integrador',
        'integrador' => 'integrador',
    ];

    public const array INSTRUMENT_MAP = [
        'self' => 'auto_evaluacion',
        'auto_evaluacion' => 'auto_evaluacion',
        'peer' => 'co_evaluacion',
        'co_evaluacion' => 'co_evaluacion',
        'teacher' => 'hetero_evaluacion',
        'hetero_evaluacion' => 'hetero_evaluacion',
    ];

    public const array ITEM_TYPE_MAP = [
        'midterm' => 'parcial',
        'parcial' => 'parcial',
        'lab' => 'laboratorio',
        'laboratorio' => 'laboratorio',
        'project' => 'proyecto',
        'proyecto' => 'proyecto',
        'workshop' => 'taller',
        'taller' => 'taller',
        'capstone' => 'actividad_integradora',
        'actividad_integradora' => 'actividad_integradora',
        'extraordinary' => 'extraordinaria',
        'extraordinaria' => 'extraordinaria',
    ];
}
