<?php

declare(strict_types=1);

namespace App\Application\Adapters;

use App\Application\DomainRules\UnegGradeConverter;
use App\Domain\Contract\AdaptationResult;
use App\Domain\Exception\AdaptationException;
use App\Domain\Model\CalificacionDto;
use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\EvaluacionItemDto;
use App\Domain\Model\NivelEstudio;
use App\Domain\Model\TipoResultado;
use App\Domain\Model\TipoUnidadCurricular;
use App\Infrastructure\Validation\OpisJsonSchemaValidator;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Adapts heterogeneous ext_lms-v1 and ext_lms-v2 JSON payloads into canonical UNEG CalificacionDto.
 */
final class ExtLmsJsonAdapter extends AbstractExternalAdapter
{
    private const array V1_KNOWN_KEYS = [
        'source_version',
        'student_dni',
        'course_code',
        'term_code',
        'scale',
        'score_pct',
        'result_kind',
        'attendance_pct',
        'eval_mode',
        'skills',
        'assessments',
        'observaciones',
        'unit_type',
        'study_level',
        'ext',
    ];

    private const array V2_KNOWN_KEYS = [
        'source_version',
        'learner',
        'course',
        'summary',
        'skills',
        'rubric',
        'observaciones',
        'unit_type',
        'study_level',
        'ext',
    ];

    private OpisJsonSchemaValidator $schemaValidator;
    private UnegGradeConverter $gradeConverter;

    public function __construct(
        ?OpisJsonSchemaValidator $schemaValidator = null,
        ?LoggerInterface $logger = null,
        ?UnegGradeConverter $gradeConverter = null,
    ) {
        parent::__construct($logger);
        $this->schemaValidator = $schemaValidator ?? new OpisJsonSchemaValidator();
        $this->gradeConverter = $gradeConverter ?? new UnegGradeConverter();
    }

    public function supports(string $sourceCode, string $contractVersion = ''): bool
    {
        return $sourceCode === 'ext_lms'
            && in_array($contractVersion, ['', 'ext_lms-v1', 'ext_lms-v2'], true);
    }

    public function adapt(array|string $rawPayload, string $contractVersion = ''): AdaptationResult
    {
        $prelimSource = $contractVersion !== '' ? $contractVersion : 'ext_lms-v1';
        $payload = $this->decodeJsonObject($rawPayload, $prelimSource);
        $sourceVersion = $this->resolveVersion($payload, $contractVersion);

        return $sourceVersion === 'ext_lms-v2'
            ? $this->adaptV2($payload, $sourceVersion)
            : $this->adaptV1($payload, $sourceVersion);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveVersion(array $payload, string $contractVersion): string
    {
        if (isset($payload['source_version']) && is_string($payload['source_version']) && $payload['source_version'] !== '') {
            return $payload['source_version'];
        }

        if ($contractVersion !== '') {
            return $contractVersion;
        }

        return (isset($payload['learner']) || isset($payload['summary']) || isset($payload['rubric']))
            ? 'ext_lms-v2'
            : 'ext_lms-v1';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function adaptV1(array $payload, string $source): AdaptationResult
    {
        $warnings = [];
        $extra = $this->collectUnexpectedKeys($payload, self::V1_KNOWN_KEYS, $source, $warnings);

        $required = ['student_dni', 'course_code', 'term_code', 'scale', 'result_kind', 'eval_mode', 'skills', 'assessments'];
        $resultKindRaw = is_string($payload['result_kind'] ?? null) ? $payload['result_kind'] : 'numeric';
        if ($resultKindRaw === 'numeric' || $resultKindRaw === 'numerica') {
            $required[] = 'score_pct';
        }

        $this->assertRequiredKeys($payload, $required, $extra['unexpectedKeys'], $source);

        $attendance = $this->extractOptionalAttendance($payload['attendance_pct'] ?? null, 'attendance_pct', $source, $warnings);
        $rawItems = is_array($payload['assessments']) ? $payload['assessments'] : [];

        return $this->buildCanonicalGradeResult(
            source: $source,
            cedula: trim((string) $payload['student_dni']),
            courseCode: trim((string) $payload['course_code']),
            termCode: trim((string) $payload['term_code']),
            scaleRaw: $payload['scale'],
            rawScore: $payload['score_pct'] ?? $resultKindRaw,
            resultKindRaw: $resultKindRaw,
            evalModeRaw: $payload['eval_mode'],
            attendancePct: $attendance,
            skills: $payload['skills'],
            rawItems: $rawItems,
            isV2Items: false,
            observaciones: is_string($payload['observaciones'] ?? null) ? $payload['observaciones'] : null,
            unitTypeRaw: $payload['unit_type'] ?? TipoUnidadCurricular::REGULAR->value,
            studyLevelRaw: $payload['study_level'] ?? NivelEstudio::PREGRADO_PROFESIONAL->value,
            warnings: $warnings,
            unexpectedKeys: $extra['unexpectedKeys'],
            preservedInExt: $extra['preservedInExt'],
            explicitExt: is_array($payload['ext'] ?? null) ? $payload['ext'] : [],
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function adaptV2(array $payload, string $source): AdaptationResult
    {
        $warnings = [];
        $extra = $this->collectUnexpectedKeys($payload, self::V2_KNOWN_KEYS, $source, $warnings);
        $this->assertRequiredKeys($payload, ['learner', 'course', 'summary', 'skills', 'rubric'], $extra['unexpectedKeys'], $source);

        $learner = is_array($payload['learner']) ? $payload['learner'] : [];
        $course = is_array($payload['course']) ? $payload['course'] : [];
        $summary = is_array($payload['summary']) ? $payload['summary'] : [];
        $rubric = is_array($payload['rubric']) ? $payload['rubric'] : [];

        $missing = $this->findMissingNestedV2Fields($learner, $course, $summary, $rubric);
        if ($missing !== []) {
            $this->logError($source, 'missing_required_field', [
                'missing_fields' => $missing,
                'unexpected_keys' => $extra['unexpectedKeys'],
            ]);

            throw AdaptationException::missingRequiredFields($source, $missing, $extra['unexpectedKeys']);
        }

        $resultKindRaw = (string) $summary['result_kind'];
        $attendance = $this->extractOptionalAttendance($summary['attendance'] ?? null, 'summary.attendance', $source, $warnings);

        return $this->buildCanonicalGradeResult(
            source: $source,
            cedula: trim((string) $learner['dni']),
            courseCode: trim((string) $course['code']),
            termCode: trim((string) $course['term']),
            scaleRaw: $summary['grade_scale'],
            rawScore: $summary['final_score'] ?? $resultKindRaw,
            resultKindRaw: $resultKindRaw,
            evalModeRaw: $summary['modality'],
            attendancePct: $attendance,
            skills: $payload['skills'],
            rawItems: $rubric['items'],
            isV2Items: true,
            observaciones: is_string($payload['observaciones'] ?? null) ? $payload['observaciones'] : null,
            unitTypeRaw: $payload['unit_type'] ?? TipoUnidadCurricular::REGULAR->value,
            studyLevelRaw: $payload['study_level'] ?? NivelEstudio::PREGRADO_PROFESIONAL->value,
            warnings: $warnings,
            unexpectedKeys: $extra['unexpectedKeys'],
            preservedInExt: $extra['preservedInExt'],
            explicitExt: is_array($payload['ext'] ?? null) ? $payload['ext'] : [],
        );
    }

    /**
     * @param array<mixed> $learner
     * @param array<mixed> $course
     * @param array<mixed> $summary
     * @param array<mixed> $rubric
     * @return list<string>
     */
    private function findMissingNestedV2Fields(array $learner, array $course, array $summary, array $rubric): array
    {
        $requiredPaths = [
            'learner.dni' => $learner['dni'] ?? null,
            'course.code' => $course['code'] ?? null,
            'course.term' => $course['term'] ?? null,
            'summary.grade_scale' => $summary['grade_scale'] ?? null,
            'summary.result_kind' => $summary['result_kind'] ?? null,
            'summary.modality' => $summary['modality'] ?? null,
            'rubric.items' => $rubric['items'] ?? null,
        ];

        $resultKindRaw = is_string($summary['result_kind'] ?? null) ? $summary['result_kind'] : 'numeric';
        if ($resultKindRaw === 'numeric' || $resultKindRaw === 'numerica') {
            $requiredPaths['summary.final_score'] = $summary['final_score'] ?? null;
        }

        $missing = [];
        foreach ($requiredPaths as $label => $value) {
            if ($this->isEmptyRequiredValue($value)) {
                $missing[] = $label;
            }
        }

        return $missing;
    }

    /**
     * @param list<string> $warnings
     * @param list<string> $unexpectedKeys
     * @param array<string, mixed> $preservedInExt
     * @param array<string, mixed> $explicitExt
     * @param array<mixed> $skills
     * @param array<mixed> $rawItems
     */
    private function buildCanonicalGradeResult(
        string $source,
        string $cedula,
        string $courseCode,
        string $termCode,
        mixed $scaleRaw,
        mixed $rawScore,
        mixed $resultKindRaw,
        mixed $evalModeRaw,
        ?float $attendancePct,
        array $skills,
        array $rawItems,
        bool $isV2Items,
        ?string $observaciones,
        mixed $unitTypeRaw,
        mixed $studyLevelRaw,
        array $warnings,
        array $unexpectedKeys,
        array $preservedInExt,
        array $explicitExt,
    ): AdaptationResult {
        $escala = EscalaOrigen::from($this->mapEnumValue($scaleRaw, LmsFieldMappings::SCALE_MAP, $source, 'scale'));
        $tipoResultado = TipoResultado::from($this->mapEnumValue($resultKindRaw, LmsFieldMappings::RESULT_KIND_MAP, $source, 'result_kind'));
        $modalidad = $this->mapEnumValue($evalModeRaw, LmsFieldMappings::EVAL_MODE_MAP, $source, 'eval_mode');
        $unitType = $unitTypeRaw instanceof TipoUnidadCurricular
            ? $unitTypeRaw
            : TipoUnidadCurricular::from((string) $unitTypeRaw);
        $studyLevel = $studyLevelRaw instanceof NivelEstudio
            ? $studyLevelRaw
            : NivelEstudio::from((string) $studyLevelRaw);

        if (!is_int($rawScore) && !is_float($rawScore) && !is_string($rawScore) && $rawScore !== null) {
            throw AdaptationException::invalidStructure($source, 'invalid_grade_value', 'Tipo de calificación inválido.');
        }

        try {
            $converted = $this->gradeConverter->convertGrade($rawScore, $escala, $tipoResultado, $unitType);
        } catch (InvalidArgumentException $e) {
            $this->logError($source, 'invalid_grade_value', ['error' => $e->getMessage()]);

            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_grade_value',
                message: $e->getMessage(),
                extraDetails: ['raw_score' => $rawScore, 'scale' => $escala->value],
            );
        }

        $evaluaciones = $this->mapEvaluationItems($rawItems, $isV2Items, $source);
        $alerts = $this->gradeConverter->collectRegulatoryAlerts($evaluaciones, $attendancePct, $studyLevel);

        $notaOriginal = ($tipoResultado === TipoResultado::NUMERICA && is_numeric($rawScore))
            ? (float) $rawScore
            : $tipoResultado->value;

        $detalle = [
            'schema_version' => '1.0',
            'fuente_version' => $source,
            'escala_origen' => $escala->value,
            'tipo_resultado' => $tipoResultado->value,
            'nota_original' => $notaOriginal,
            'modalidad_evaluacion' => $modalidad,
            'competencias' => array_values(array_map('strval', $skills)),
            'evaluaciones' => array_map(static fn (EvaluacionItemDto $item): array => $item->toArray(), $evaluaciones),
            'ext' => array_merge($explicitExt, $preservedInExt),
        ];

        if ($alerts !== []) {
            $detalle['alertas_reglamentarias'] = $alerts;
        }
        if ($observaciones !== null && $observaciones !== '') {
            $detalle['observaciones'] = $observaciones;
        }

        $this->schemaValidator->assertValid(
            $detalle,
            OpisJsonSchemaValidator::SCHEMA_CALIFICACION_DETALLE,
            $source,
        );

        $dto = new CalificacionDto(
            cedula: $cedula,
            asignaturaCodigo: $courseCode,
            periodoCodigo: $termCode,
            notaDefinitiva: $converted['nota_definitiva'],
            notaPorcentual: $converted['nota_porcentual'],
            tipoResultado: $converted['tipo_resultado'],
            escalaOrigen: $converted['escala_origen'],
            estadoAprobacion: $converted['estado_aprobacion'],
            porcentajeAsistencia: $attendancePct,
            detalleEvaluacionJson: $detalle,
        );

        return new AdaptationResult(
            sourceVersion: $source,
            canonicalData: $dto->toArray(),
            warnings: $warnings,
            unexpectedKeys: $unexpectedKeys,
            preservedInExt: $preservedInExt,
        );
    }

    /**
     * @param array<mixed> $rawItems
     * @return list<EvaluacionItemDto>
     */
    private function mapEvaluationItems(array $rawItems, bool $isV2, string $source): array
    {
        $items = [];

        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                throw AdaptationException::invalidStructure($source, 'invalid_evaluation_item', 'Cada ítem evaluativo debe ser un objeto.');
            }

            $momentoRaw = $isV2 ? ($item['stage'] ?? null) : ($item['phase'] ?? null);
            $instrumentoRaw = $isV2 ? ($item['method'] ?? null) : ($item['technique'] ?? null);
            $tipoRaw = $isV2 ? ($item['type'] ?? null) : ($item['kind'] ?? null);
            $tituloRaw = $isV2 ? ($item['title'] ?? null) : ($item['label'] ?? null);
            $pctRaw = $isV2 ? ($item['score_pct'] ?? null) : ($item['pct'] ?? null);
            $weightRaw = $item['weight'] ?? null;

            if ($this->isEmptyRequiredValue($tituloRaw) || !is_numeric($pctRaw)) {
                throw AdaptationException::missingRequiredFields(
                    $source,
                    [$isV2 ? 'rubric.items[].title/score_pct' : 'assessments[].label/pct'],
                );
            }

            $items[] = new EvaluacionItemDto(
                momento: $this->mapEnumValue($momentoRaw, LmsFieldMappings::MOMENT_MAP, $source, 'momento'),
                instrumento: $this->mapEnumValue($instrumentoRaw, LmsFieldMappings::INSTRUMENT_MAP, $source, 'instrumento'),
                tipo: $this->mapEnumValue($tipoRaw, LmsFieldMappings::ITEM_TYPE_MAP, $source, 'tipo'),
                titulo: trim((string) $tituloRaw),
                notaPorcentaje: (float) $pctRaw,
                ponderacion: $weightRaw !== null ? (float) $weightRaw : null,
            );
        }

        return $items;
    }

    /**
     * @param list<string> $warnings
     */
    private function extractOptionalAttendance(
        mixed $rawAttendance,
        string $fieldName,
        string $source,
        array &$warnings,
    ): ?float {
        if ($rawAttendance === null) {
            $this->recordWarning(
                $source,
                sprintf("Atributo opcional '%s' ausente; se aplica fallback explícito null.", $fieldName),
                $warnings,
                ['field' => $fieldName],
            );

            return null;
        }

        if (!is_int($rawAttendance) && !is_float($rawAttendance) && !is_numeric($rawAttendance)) {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_attendance',
                message: sprintf("El campo '%s' debe ser numérico entre 0 y 100.", $fieldName),
            );
        }

        return (float) $rawAttendance;
    }
}
