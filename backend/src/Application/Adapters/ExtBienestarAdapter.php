<?php

declare(strict_types=1);

namespace App\Application\Adapters;

use App\Domain\Contract\AdaptationResult;
use App\Domain\Exception\AdaptationException;
use App\Domain\Model\BeneficioSocioeconomicoDto;

/**
 * Adapts ext_bienestar-v1 payloads into partial BSEUNEG benefit enrichment DTOs.
 */
final class ExtBienestarAdapter extends AbstractExternalAdapter
{
    private const string SOURCE_VERSION = 'ext_bienestar-v1';

    private const array REQUIRED_KEYS = [
        'citizen_id',
        'grant_category',
        'term_code',
        'coverage_pct',
        'weekly_hours',
        'social_service_done',
    ];

    private const array KNOWN_KEYS = [
        'source_version',
        'citizen_id',
        'grant_category',
        'term_code',
        'coverage_pct',
        'weekly_hours',
        'social_service_done',
        'external_ref',
        'ext',
    ];

    private const array GRANT_MAP = [
        'basic_scholarship' => 'beca_basica',
        'residence_scholarship' => 'beca_residencia',
        'excellence_scholarship' => 'beca_excelencia',
        'integral_assistantship' => 'ayudantia_formacion_integral',
        'basic_prof_assistantship' => 'ayudantia_basica_profesional',
        'work_study_assistant' => 'ayudantia_basica_profesional',
        'sports_assistantship' => 'ayudantia_deportiva',
        'cultural_assistantship' => 'ayudantia_cultural',
        'teaching_assistant' => 'preparador',
        'student_advisor' => 'estudiante_asesor',
    ];

    public function supports(string $sourceCode, string $contractVersion = ''): bool
    {
        return $sourceCode === 'ext_bienestar'
            && ($contractVersion === '' || $contractVersion === self::SOURCE_VERSION);
    }

    public function adapt(array|string $rawPayload, string $contractVersion = ''): AdaptationResult
    {
        $source = $contractVersion !== '' ? $contractVersion : self::SOURCE_VERSION;
        $payload = $this->decodeJsonObject($rawPayload, $source);

        $warnings = [];
        $extra = $this->collectUnexpectedKeys($payload, self::KNOWN_KEYS, $source, $warnings);
        $this->assertRequiredKeys($payload, self::REQUIRED_KEYS, $extra['unexpectedKeys'], $source);

        $coverage = $payload['coverage_pct'];
        if (!is_int($coverage) && !is_float($coverage)) {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_coverage_pct',
                message: 'El campo coverage_pct debe ser numérico entre 0 y 100.',
            );
        }

        $coverageFloat = (float) $coverage;
        if ($coverageFloat < 0.0 || $coverageFloat > 100.0) {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_coverage_pct',
                message: 'El porcentaje de cobertura debe estar entre 0 y 100.',
            );
        }

        $weeklyHours = (int) $payload['weekly_hours'];
        if ($weeklyHours < 0 || $weeklyHours > 40) {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_weekly_hours',
                message: 'Las horas semanales deben estar entre 0 y 40.',
            );
        }

        $tipo = $this->mapEnumValue($payload['grant_category'], self::GRANT_MAP, $source, 'grant_category');
        $extMerged = array_merge(
            is_array($payload['ext'] ?? null) ? $payload['ext'] : [],
            $extra['preservedInExt'],
        );

        $dto = new BeneficioSocioeconomicoDto(
            cedula: trim((string) $payload['citizen_id']),
            tipo: $tipo,
            lapsoVigencia: trim((string) $payload['term_code']),
            porcentajeCobertura: $coverageFloat,
            horasSemanales: $weeklyHours,
            actividadSocialCumplida: (bool) $payload['social_service_done'],
            fuente: self::SOURCE_VERSION,
            ext: $extMerged,
        );

        $fragment = $dto->toProfileFragment();
        if (isset($payload['external_ref']) && is_string($payload['external_ref']) && trim($payload['external_ref']) !== '') {
            $fragment['referencia_externa'] = trim($payload['external_ref']);
        }

        return new AdaptationResult(
            sourceVersion: self::SOURCE_VERSION,
            canonicalData: [
                'cedula' => $dto->cedula,
                'beneficio_socioeconomico' => $fragment,
            ],
            warnings: $warnings,
            unexpectedKeys: $extra['unexpectedKeys'],
            preservedInExt: $extra['preservedInExt'],
        );
    }
}
