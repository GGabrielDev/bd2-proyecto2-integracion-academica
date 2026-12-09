<?php

declare(strict_types=1);

namespace App\Application\UseCases;

use App\Domain\Exception\AdaptationException;
use App\Domain\Model\AsignaturaDto;
use App\Domain\Model\BeneficioSocioeconomicoDto;
use App\Domain\Model\CalificacionDto;
use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\EstadoAprobacion;
use App\Domain\Model\EstatusCace;
use App\Domain\Model\EstudianteDto;
use App\Domain\Model\InscripcionDto;
use App\Domain\Model\NivelEstudio;
use App\Domain\Model\PeriodoAcademicoDto;
use App\Domain\Model\SedeUneg;
use App\Domain\Model\TipoAlumno;
use App\Domain\Model\TipoResultado;
use App\Domain\Model\TipoUnidadCurricular;
use Psr\Log\LoggerInterface;

/**
 * Shared internal helper converting adapted canonical payloads into typed UNEG Domain DTOs.
 */
final class CanonicalDtoHydrator
{
    private const array TERM_KIND_MAP = [
        'regular_semester' => 'semestre_regular',
        'semestre_regular' => 'semestre_regular',
        'intensive_vacation' => 'civa_intensivo',
        'civa_intensivo' => 'civa_intensivo',
        'postgrad_trimester' => 'trimestre_postgrado',
        'trimestre_postgrado' => 'trimestre_postgrado',
        'postgrad_modular' => 'modular_postgrado',
        'modular_postgrado' => 'modular_postgrado',
    ];

    private const array UNIT_CATEGORY_MAP = [
        'regular_subject' => TipoUnidadCurricular::REGULAR->value,
        'regular' => TipoUnidadCurricular::REGULAR->value,
        'human_development_workshop' => TipoUnidadCurricular::TALLER_DESARROLLO_HUMANO->value,
        'taller_desarrollo_humano' => TipoUnidadCurricular::TALLER_DESARROLLO_HUMANO->value,
        'research_project' => TipoUnidadCurricular::PROYECTO_INVESTIGACION->value,
        'proyecto_investigacion' => TipoUnidadCurricular::PROYECTO_INVESTIGACION->value,
    ];

    /** @var list<string> */
    private const array PERIODO_KNOWN_KEYS = [
        'source_version',
        'term_code',
        'codigo',
        'term_name',
        'nombre',
        'term_kind',
        'tipo_lapso',
        'starts_on',
        'fecha_inicio',
        'ends_on',
        'fecha_fin',
        'is_active',
        'activo',
        'ext',
    ];

    /** @var list<string> */
    private const array ASIGNATURA_KNOWN_KEYS = [
        'source_version',
        'course_code',
        'codigo',
        'title',
        'nombre',
        'description',
        'descripcion',
        'unit_category',
        'tipo_unidad',
        'credit_units',
        'creditos',
        'knowledge_area',
        'area_conocimiento',
        'department',
        'departamento',
        'active',
        'activa',
        'ext',
    ];

    /**
     * @param array<string, mixed> $canonical
     */
    public static function toEstudianteDto(array $canonical): EstudianteDto
    {
        return new EstudianteDto(
            cedula: (string) $canonical['cedula'],
            nombres: (string) $canonical['nombres'],
            apellidos: (string) $canonical['apellidos'],
            emailInstitucional: (string) $canonical['email_institucional'],
            sede: SedeUneg::from((string) $canonical['sede']),
            proyectoCarrera: (string) $canonical['proyecto_carrera'],
            nivelEstudio: NivelEstudio::from((string) $canonical['nivel_estudio']),
            tipoAlumno: TipoAlumno::from((string) $canonical['tipo_alumno']),
            cohorte: (int) $canonical['cohorte'],
            estadoAcademico: EstatusCace::from((string) $canonical['estado_academico']),
            perfilJson: is_array($canonical['perfil_json'] ?? null) ? $canonical['perfil_json'] : ['schema_version' => '1.0'],
            fuenteVersion: (string) ($canonical['fuente_version'] ?? 'ext_admision-v1'),
        );
    }

    /**
     * @param array<string, mixed> $canonical
     */
    public static function toBeneficioDto(array $canonical): BeneficioSocioeconomicoDto
    {
        $beneficio = is_array($canonical['beneficio_socioeconomico'] ?? null)
            ? $canonical['beneficio_socioeconomico']
            : [];

        return new BeneficioSocioeconomicoDto(
            cedula: (string) $canonical['cedula'],
            tipo: (string) $beneficio['tipo'],
            lapsoVigencia: (string) $beneficio['lapso_vigencia'],
            porcentajeCobertura: (float) $beneficio['porcentaje_cobertura'],
            horasSemanales: (int) $beneficio['horas_semanales'],
            actividadSocialCumplida: (bool) $beneficio['actividad_social_cumplida'],
            fuente: (string) ($beneficio['fuente'] ?? 'ext_bienestar-v1'),
            ext: is_array($beneficio['ext'] ?? null) ? $beneficio['ext'] : [],
        );
    }

    /**
     * @param array<string, mixed> $rawTerm
     */
    public static function toPeriodoDto(array $rawTerm): PeriodoAcademicoDto
    {
        $codigo = trim((string) ($rawTerm['term_code'] ?? $rawTerm['codigo'] ?? ''));
        $nombre = trim((string) ($rawTerm['term_name'] ?? $rawTerm['nombre'] ?? ''));
        $kindRaw = trim((string) ($rawTerm['term_kind'] ?? $rawTerm['tipo_lapso'] ?? ''));
        $startsOn = trim((string) ($rawTerm['starts_on'] ?? $rawTerm['fecha_inicio'] ?? ''));
        $endsOn = trim((string) ($rawTerm['ends_on'] ?? $rawTerm['fecha_fin'] ?? ''));

        if ($codigo === '' || $nombre === '' || $kindRaw === '' || $startsOn === '' || $endsOn === '') {
            throw AdaptationException::missingRequiredFields(
                'ext_registro-v1',
                ['term_code', 'term_name', 'term_kind', 'starts_on', 'ends_on'],
            );
        }

        if (!isset(self::TERM_KIND_MAP[$kindRaw])) {
            throw AdaptationException::invalidStructure(
                'ext_registro-v1',
                'invalid_term_kind',
                sprintf('Tipo de lapso desconocido "%s".', $kindRaw),
            );
        }

        return new PeriodoAcademicoDto(
            codigo: $codigo,
            nombre: $nombre,
            tipoLapso: self::TERM_KIND_MAP[$kindRaw],
            fechaInicio: $startsOn,
            fechaFin: $endsOn,
            activo: (bool) ($rawTerm['is_active'] ?? $rawTerm['activo'] ?? true),
        );
    }

    /**
     * @param array<string, mixed> $rawCourse
     */
    public static function toAsignaturaDto(array $rawCourse): AsignaturaDto
    {
        $codigo = trim((string) ($rawCourse['course_code'] ?? $rawCourse['codigo'] ?? ''));
        $nombre = trim((string) ($rawCourse['title'] ?? $rawCourse['nombre'] ?? ''));
        $catRaw = trim((string) ($rawCourse['unit_category'] ?? $rawCourse['tipo_unidad'] ?? ''));
        $creditosRaw = $rawCourse['credit_units'] ?? $rawCourse['creditos'] ?? null;
        $area = trim((string) ($rawCourse['knowledge_area'] ?? $rawCourse['area_conocimiento'] ?? ''));
        $depto = trim((string) ($rawCourse['department'] ?? $rawCourse['departamento'] ?? ''));

        if ($codigo === '' || $nombre === '' || $catRaw === '' || !is_numeric($creditosRaw) || $area === '' || $depto === '') {
            throw AdaptationException::missingRequiredFields(
                'ext_registro-v1',
                ['course_code', 'title', 'unit_category', 'credit_units', 'knowledge_area', 'department'],
            );
        }

        if (!isset(self::UNIT_CATEGORY_MAP[$catRaw])) {
            throw AdaptationException::invalidStructure(
                'ext_registro-v1',
                'invalid_unit_category',
                sprintf('Categoría de unidad curricular desconocida "%s".', $catRaw),
            );
        }

        $tipoUnidad = TipoUnidadCurricular::from(self::UNIT_CATEGORY_MAP[$catRaw]);
        $creditos = (int) $creditosRaw;

        return new AsignaturaDto(
            codigo: $codigo,
            nombre: $nombre,
            descripcion: isset($rawCourse['description']) ? (string) $rawCourse['description'] : (isset($rawCourse['descripcion']) ? (string) $rawCourse['descripcion'] : null),
            tipoUnidad: $tipoUnidad,
            creditos: $creditos,
            areaConocimiento: $area,
            departamento: $depto,
            activa: (bool) ($rawCourse['active'] ?? $rawCourse['activa'] ?? true),
        );
    }

    /**
     * @param array<string, mixed> $canonical
     */
    public static function toInscripcionDto(array $canonical): InscripcionDto
    {
        return new InscripcionDto(
            cedula: (string) $canonical['cedula'],
            asignaturaCodigo: (string) $canonical['asignatura_codigo'],
            periodoCodigo: (string) $canonical['periodo_codigo'],
            seccion: (string) $canonical['seccion'],
            intentoNumero: (int) $canonical['intento_numero'],
            modalidadCursado: (string) $canonical['modalidad_cursado'],
            estadoInscripcion: (string) $canonical['estado_inscripcion'],
            fechaInscripcion: (string) $canonical['fecha_inscripcion'],
        );
    }

    /**
     * @param array<string, mixed> $canonical
     */
    public static function toCalificacionDto(array $canonical): CalificacionDto
    {
        return new CalificacionDto(
            cedula: (string) $canonical['cedula'],
            asignaturaCodigo: (string) $canonical['asignatura_codigo'],
            periodoCodigo: (string) $canonical['periodo_codigo'],
            notaDefinitiva: isset($canonical['nota_definitiva']) ? (int) $canonical['nota_definitiva'] : null,
            notaPorcentual: isset($canonical['nota_porcentual']) ? (float) $canonical['nota_porcentual'] : null,
            tipoResultado: TipoResultado::from((string) $canonical['tipo_resultado']),
            escalaOrigen: EscalaOrigen::from((string) $canonical['escala_origen']),
            estadoAprobacion: EstadoAprobacion::from((string) $canonical['estado_aprobacion']),
            porcentajeAsistencia: isset($canonical['porcentaje_asistencia']) ? (float) $canonical['porcentaje_asistencia'] : null,
            detalleEvaluacionJson: is_array($canonical['detalle_evaluacion_json'] ?? null)
                ? $canonical['detalle_evaluacion_json']
                : [],
        );
    }

    /**
     * @param array<string, mixed> $rawTerm
     * @return list<string>
     */
    public static function extractPeriodoWarnings(array $rawTerm, ?LoggerInterface $logger = null): array
    {
        return self::extractUnknownKeyWarnings($rawTerm, self::PERIODO_KNOWN_KEYS, 'ext_registro-v1 (periodo)', $logger);
    }

    /**
     * @param array<string, mixed> $rawCourse
     * @return list<string>
     */
    public static function extractAsignaturaWarnings(array $rawCourse, ?LoggerInterface $logger = null): array
    {
        return self::extractUnknownKeyWarnings($rawCourse, self::ASIGNATURA_KNOWN_KEYS, 'ext_registro-v1 (asignatura)', $logger);
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<string> $knownKeys
     * @return list<string>
     */
    private static function extractUnknownKeyWarnings(
        array $raw,
        array $knownKeys,
        string $sourceLabel,
        ?LoggerInterface $logger,
    ): array {
        $warnings = [];
        foreach (array_keys($raw) as $key) {
            $stringKey = (string) $key;
            if (!in_array($stringKey, $knownKeys, true)) {
                $message = sprintf(
                    "advertencia_adaptacion [%s]: Atributo opcional desconocido '%s' no mapeado al modelo relacional.",
                    $sourceLabel,
                    $stringKey
                );
                $warnings[] = $message;
                $logger?->warning($message, [
                    'source' => $sourceLabel,
                    'event' => 'advertencia_adaptacion',
                    'key' => $stringKey,
                ]);
            }
        }

        return $warnings;
    }

    public static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
