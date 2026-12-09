<?php

declare(strict_types=1);

namespace App\Application\Adapters;

use App\Domain\Contract\AdaptationResult;
use App\Domain\Exception\AdaptationException;
use App\Domain\Model\EstadoInscripcion;
use App\Domain\Model\InscripcionDto;

/**
 * Adapts ext_registro-v1 payloads into canonical UNEG InscripcionDto records.
 */
final class ExtRegistroAdapter extends AbstractExternalAdapter
{
    private const string SOURCE_VERSION = 'ext_registro-v1';

    private const array REQUIRED_KEYS = [
        'student_dni',
        'course_code',
        'term_code',
        'section_id',
        'attempt',
        'delivery_mode',
        'enrollment_state',
        'enrolled_at',
    ];

    private const array KNOWN_KEYS = [
        'source_version',
        'student_dni',
        'course_code',
        'term_code',
        'section_id',
        'attempt',
        'delivery_mode',
        'enrollment_state',
        'enrolled_at',
        'ext',
    ];

    private const array DELIVERY_MAP = [
        'in_person' => 'presencial',
        'distance' => 'distancia',
        'online' => 'distancia',
        'tutorial' => 'tutorial',
    ];

    private const array ENROLLMENT_STATE_MAP = [
        'active' => EstadoInscripcion::INSCRITO->value,
        'enrolled' => EstadoInscripcion::INSCRITO->value,
        'dropped' => EstadoInscripcion::RETIRADO->value,
        'completed' => EstadoInscripcion::APROBADO->value,
        'passed' => EstadoInscripcion::APROBADO->value,
        'failed' => EstadoInscripcion::REPROBADO->value,
        'abandoned' => EstadoInscripcion::ABANDONO->value,
        'ob' => EstadoInscripcion::OBSERVACION_OB->value,
    ];

    public function supports(string $sourceCode, string $contractVersion = ''): bool
    {
        return $sourceCode === 'ext_registro'
            && ($contractVersion === '' || $contractVersion === self::SOURCE_VERSION);
    }

    public function adapt(array|string $rawPayload, string $contractVersion = ''): AdaptationResult
    {
        $source = $contractVersion !== '' ? $contractVersion : self::SOURCE_VERSION;
        $payload = $this->decodeJsonObject($rawPayload, $source);

        $warnings = [];
        $extra = $this->collectUnexpectedKeys($payload, self::KNOWN_KEYS, $source, $warnings);
        $this->assertRequiredKeys($payload, self::REQUIRED_KEYS, $extra['unexpectedKeys'], $source);

        $attempt = (int) $payload['attempt'];
        if ($attempt < 1 || $attempt > 5) {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_attempt',
                message: 'El número de intento debe estar entre 1 y 5.',
            );
        }

        $modalidad = $this->mapEnumValue($payload['delivery_mode'], self::DELIVERY_MAP, $source, 'delivery_mode');
        $estado = $this->mapEnumValue($payload['enrollment_state'], self::ENROLLMENT_STATE_MAP, $source, 'enrollment_state');

        $dto = new InscripcionDto(
            cedula: trim((string) $payload['student_dni']),
            asignaturaCodigo: trim((string) $payload['course_code']),
            periodoCodigo: trim((string) $payload['term_code']),
            seccion: trim((string) $payload['section_id']),
            intentoNumero: $attempt,
            modalidadCursado: $modalidad,
            estadoInscripcion: $estado,
            fechaInscripcion: trim((string) $payload['enrolled_at']),
        );

        return new AdaptationResult(
            sourceVersion: self::SOURCE_VERSION,
            canonicalData: $dto->toArray(),
            warnings: $warnings,
            unexpectedKeys: $extra['unexpectedKeys'],
            preservedInExt: $extra['preservedInExt'],
        );
    }
}
