<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical identifiers of the four heterogeneous external source systems.
 */
enum FuenteExterna: string
{
    case EXT_ADMISION = 'ext_admision';
    case EXT_BIENESTAR = 'ext_bienestar';
    case EXT_REGISTRO = 'ext_registro';
    case EXT_LMS = 'ext_lms';
}
