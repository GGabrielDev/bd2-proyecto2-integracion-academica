<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Exception\AdaptationException;
use App\Domain\Model\AsignaturaDto;
use App\Domain\Model\BeneficioSocioeconomicoDto;
use App\Domain\Model\CalificacionDto;
use App\Domain\Model\EstudianteDto;
use App\Domain\Model\InscripcionDto;
use App\Domain\Model\PeriodoAcademicoDto;
use App\Domain\Policy\SourceOfTruthPolicy;
use PDO;
use Throwable;

/**
 * Native PDO persistence repository handling ingestion batches, event logging,
 * Source of Truth reconciliation, dependency isolation, and transactional grade history.
 */
final class PdoIngestionRepository extends AbstractPdoRepository
{
    /** @var list<string> */
    private const array ALLOWED_ENTITY_TYPES = [
        'estudiante',
        'beneficio_socioeconomico',
        'asignatura',
        'periodo',
        'inscripcion',
        'calificacion',
        'acta_xml',
    ];

    /** @var list<string> */
    private const array ALLOWED_EVENT_STATES = [
        'integrado',
        'advertencia_adaptacion',
        'error_adaptacion',
        'dependencia_faltante',
        'omitido_precedencia',
    ];

    /** @var list<string> */
    private const array ALLOWED_BATCH_STATES = [
        'completado',
        'completado_con_advertencias',
        'parcial_con_errores',
        'fallido',
    ];

    public function __construct(
        PDO $pdo,
        private readonly SourceOfTruthPolicy $sourceOfTruthPolicy = new SourceOfTruthPolicy(),
    ) {
        parent::__construct($pdo);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findFuenteByCodigo(string $codigo): ?array
    {
        $stmt = $this->prepareAndExecute(
            'SELECT id, codigo, nombre, dominio_autoritativo, version_activa, endpoint_base, config_json, prioridad_precedencia, activo
             FROM sistemas_fuente
             WHERE codigo = :codigo
             LIMIT 1',
            ['codigo' => $codigo]
        );
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    public function beginBatch(
        string $uuidLote,
        int $sistemaFuenteId,
        string $versionContrato,
        int $totalRecibidos = 0,
    ): int {
        $this->prepareAndExecute(
            'INSERT INTO ingesta_lotes (
                uuid_lote, sistema_fuente_id, version_contrato, estado_lote, total_recibidos
            ) VALUES (
                :uuid_lote, :sistema_fuente_id, :version_contrato, :estado_lote, :total_recibidos
            )',
            [
                'uuid_lote' => $uuidLote,
                'sistema_fuente_id' => $sistemaFuenteId,
                'version_contrato' => $versionContrato,
                'estado_lote' => 'completado',
                'total_recibidos' => max(0, $totalRecibidos),
            ]
        );

        return (int) $this->pdo->lastInsertId();
    }

    public function attachBatchSnapshot(
        int $loteId,
        int $almacenamientoId,
        string $storageKey,
        string $sha256,
    ): void {
        $this->prepareAndExecute(
            'UPDATE ingesta_lotes
             SET almacenamiento_id = :almacenamiento_id,
                 snapshot_storage_key = :storage_key,
                 snapshot_sha256 = :sha256
             WHERE id = :lote_id',
            [
                'almacenamiento_id' => $almacenamientoId,
                'storage_key' => $storageKey,
                'sha256' => $sha256,
                'lote_id' => $loteId,
            ]
        );
    }

    public function finishBatch(
        int $loteId,
        int $totalRecibidos,
        int $totalIntegrados,
        int $totalAdvertencias,
        int $totalErrores,
        ?string $estadoLote = null,
    ): string {
        $resolvedState = $estadoLote !== null
            ? $this->assertInWhitelist($estadoLote, self::ALLOWED_BATCH_STATES, 'estado_lote')
            : $this->resolveBatchState($totalRecibidos, $totalIntegrados, $totalAdvertencias, $totalErrores);

        $this->prepareAndExecute(
            'UPDATE ingesta_lotes
             SET estado_lote = :estado_lote,
                 total_recibidos = :total_recibidos,
                 total_integrados = :total_integrados,
                 total_advertencias = :total_advertencias,
                 total_errores = :total_errores,
                 finalizado_en = CURRENT_TIMESTAMP(3)
             WHERE id = :lote_id',
            [
                'estado_lote' => $resolvedState,
                'total_recibidos' => max(0, $totalRecibidos),
                'total_integrados' => max(0, $totalIntegrados),
                'total_advertencias' => max(0, $totalAdvertencias),
                'total_errores' => max(0, $totalErrores),
                'lote_id' => $loteId,
            ]
        );

        return $resolvedState;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBatchByUuid(string $uuidLote): ?array
    {
        $stmt = $this->prepareAndExecute(
            'SELECT il.*, sf.codigo AS sistema_fuente_codigo
             FROM ingesta_lotes il
             INNER JOIN sistemas_fuente sf ON sf.id = il.sistema_fuente_id
             WHERE il.uuid_lote = :uuid_lote
             LIMIT 1',
            ['uuid_lote' => $uuidLote]
        );
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $payloadRaw
     * @param array<string, mixed>|null $errores
     */
    public function recordEvent(
        int $loteId,
        string $entidadTipo,
        string $claveNatural,
        string $versionContrato,
        string $estado,
        ?string $motivoError,
        array $payloadRaw,
        ?array $errores = null,
    ): int {
        $this->assertInWhitelist($entidadTipo, self::ALLOWED_ENTITY_TYPES, 'entidad_tipo');
        $this->assertInWhitelist($estado, self::ALLOWED_EVENT_STATES, 'estado');

        $rawJson = $this->encodeJsonObject($payloadRaw);
        $checksum = hash('sha256', $rawJson);
        $erroresJson = $errores !== null ? $this->encodeJsonValue($errores) : null;

        $this->prepareAndExecute(
            'INSERT INTO ingesta_eventos (
                lote_id, entidad_tipo, clave_natural, version_contrato, estado,
                motivo_error, checksum_payload_sha256, payload_raw_json, errores_json
            ) VALUES (
                :lote_id, :entidad_tipo, :clave_natural, :version_contrato, :estado,
                :motivo_error, :checksum, :payload_raw_json, :errores_json
            )',
            [
                'lote_id' => $loteId,
                'entidad_tipo' => $entidadTipo,
                'clave_natural' => substr($claveNatural, 0, 120),
                'version_contrato' => substr($versionContrato, 0, 20),
                'estado' => $estado,
                'motivo_error' => $motivoError !== null ? substr($motivoError, 0, 60) : null,
                'checksum' => $checksum,
                'payload_raw_json' => $rawJson,
                'errores_json' => $erroresJson,
            ]
        );

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Upserts a UNEG student keyed by cedula, enforcing ext_admision as sole Source of Truth.
     *
     * @param array<string, mixed> $rawPayload
     * @param list<string> $warnings
     * @return array{status: string, estudiante_id: ?int, evento_id: int}
     */
    public function upsertEstudiante(
        int $loteId,
        int $sistemaFuenteId,
        string $sourceCode,
        EstudianteDto $dto,
        array $rawPayload,
        array $warnings = [],
    ): array {
        if (!$this->sourceOfTruthPolicy->canModifyStudentIdentity($sourceCode)) {
            return $this->runInTransaction(function () use ($loteId, $sourceCode, $dto, $rawPayload): array {
                $eventoId = $this->recordEvent(
                    loteId: $loteId,
                    entidadTipo: 'estudiante',
                    claveNatural: $dto->cedula,
                    versionContrato: $dto->fuenteVersion,
                    estado: 'omitido_precedencia',
                    motivoError: 'source_of_truth_conflict',
                    payloadRaw: $rawPayload,
                    errores: [
                        'source' => $sourceCode,
                        'authoritative_source' => $this->sourceOfTruthPolicy->authoritativeSourceFor(SourceOfTruthPolicy::DOMAIN_ESTUDIANTES)->value,
                        'domain' => SourceOfTruthPolicy::DOMAIN_ESTUDIANTES,
                    ],
                );
                $this->recordPrecedenceConflictAudit($sourceCode, 'estudiantes', $dto->cedula, $dto->toArray());

                return ['status' => 'omitido_precedencia', 'estudiante_id' => null, 'evento_id' => $eventoId];
            });
        }

        return $this->runInTransaction(function () use ($loteId, $sistemaFuenteId, $dto, $rawPayload, $warnings): array {
            $perfil = $this->normalizePerfilJson($dto);

            $this->prepareAndExecute(
                "INSERT INTO estudiantes (
                    cedula, nombres, apellidos, email_institucional, sede, proyecto_carrera,
                    nivel_estudio, tipo_alumno, cohorte, estado_academico, perfil_json, fuente_maestra_id
                ) VALUES (
                    :cedula, :nombres, :apellidos, :email_institucional, :sede, :proyecto_carrera,
                    :nivel_estudio, :tipo_alumno, :cohorte, :estado_academico, :perfil_json, :fuente_maestra_id
                ) AS new_est
                ON DUPLICATE KEY UPDATE
                    nombres = new_est.nombres,
                    apellidos = new_est.apellidos,
                    email_institucional = new_est.email_institucional,
                    sede = new_est.sede,
                    proyecto_carrera = new_est.proyecto_carrera,
                    nivel_estudio = new_est.nivel_estudio,
                    tipo_alumno = new_est.tipo_alumno,
                    cohorte = new_est.cohorte,
                    estado_academico = new_est.estado_academico,
                    perfil_json = CASE
                        WHEN JSON_EXTRACT(estudiantes.perfil_json, '$.beneficio_socioeconomico') IS NOT NULL
                         AND JSON_TYPE(JSON_EXTRACT(estudiantes.perfil_json, '$.beneficio_socioeconomico')) <> 'NULL'
                         AND (
                             JSON_EXTRACT(new_est.perfil_json, '$.beneficio_socioeconomico') IS NULL
                             OR JSON_TYPE(JSON_EXTRACT(new_est.perfil_json, '$.beneficio_socioeconomico')) = 'NULL'
                         )
                        THEN JSON_SET(new_est.perfil_json, '$.beneficio_socioeconomico', JSON_EXTRACT(estudiantes.perfil_json, '$.beneficio_socioeconomico'))
                        ELSE new_est.perfil_json
                    END,
                    fuente_maestra_id = new_est.fuente_maestra_id",
                [
                    'cedula' => $dto->cedula,
                    'nombres' => $dto->nombres,
                    'apellidos' => $dto->apellidos,
                    'email_institucional' => $dto->emailInstitucional,
                    'sede' => $dto->sede->value,
                    'proyecto_carrera' => $dto->proyectoCarrera,
                    'nivel_estudio' => $dto->nivelEstudio->value,
                    'tipo_alumno' => $dto->tipoAlumno->value,
                    'cohorte' => $dto->cohorte,
                    'estado_academico' => $dto->estadoAcademico->value,
                    'perfil_json' => $this->encodeJsonObject($perfil),
                    'fuente_maestra_id' => $sistemaFuenteId,
                ]
            );

            $estudianteId = $this->findEstudianteIdByCedula($dto->cedula);
            $estadoEvento = $warnings !== [] ? 'advertencia_adaptacion' : 'integrado';
            $eventoId = $this->recordEvent(
                loteId: $loteId,
                entidadTipo: 'estudiante',
                claveNatural: $dto->cedula,
                versionContrato: $dto->fuenteVersion,
                estado: $estadoEvento,
                motivoError: null,
                payloadRaw: $rawPayload,
                errores: $warnings !== [] ? ['warnings' => $warnings] : null,
            );

            return ['status' => $estadoEvento, 'estudiante_id' => $estudianteId, 'evento_id' => $eventoId];
        });
    }

    /**
     * Partially enriches estudiantes.perfil_json.beneficio_socioeconomico exclusively for ext_bienestar.
     *
     * @param array<string, mixed> $rawPayload
     * @param list<string> $warnings
     * @return array{status: string, estudiante_id: ?int, evento_id: int}
     */
    public function enrichBeneficioSocioeconomico(
        int $loteId,
        string $sourceCode,
        BeneficioSocioeconomicoDto $dto,
        array $rawPayload,
        array $warnings = [],
    ): array {
        if (!$this->sourceOfTruthPolicy->canModifyBenefit($sourceCode)) {
            return $this->runInTransaction(function () use ($loteId, $sourceCode, $dto, $rawPayload): array {
                $eventoId = $this->recordEvent(
                    loteId: $loteId,
                    entidadTipo: 'beneficio_socioeconomico',
                    claveNatural: $dto->cedula,
                    versionContrato: $dto->fuente,
                    estado: 'omitido_precedencia',
                    motivoError: 'source_of_truth_conflict',
                    payloadRaw: $rawPayload,
                    errores: [
                        'source' => $sourceCode,
                        'authoritative_source' => $this->sourceOfTruthPolicy->authoritativeSourceFor(SourceOfTruthPolicy::DOMAIN_BENEFICIOS)->value,
                    ],
                );
                $this->recordPrecedenceConflictAudit($sourceCode, 'estudiantes.beneficio_socioeconomico', $dto->cedula, $dto->toProfileFragment());

                return ['status' => 'omitido_precedencia', 'estudiante_id' => null, 'evento_id' => $eventoId];
            });
        }

        return $this->runInTransaction(function () use ($loteId, $dto, $rawPayload, $warnings): array {
            $stmt = $this->prepareAndExecute(
                'SELECT id FROM estudiantes WHERE cedula = :cedula LIMIT 1 FOR UPDATE',
                ['cedula' => $dto->cedula]
            );
            $estudianteId = $stmt->fetchColumn();

            if ($estudianteId === false) {
                $eventoId = $this->recordEvent(
                    loteId: $loteId,
                    entidadTipo: 'beneficio_socioeconomico',
                    claveNatural: $dto->cedula,
                    versionContrato: $dto->fuente,
                    estado: 'dependencia_faltante',
                    motivoError: 'dependencia_faltante',
                    payloadRaw: $rawPayload,
                    errores: ['missing_dependency' => 'estudiante', 'cedula' => $dto->cedula],
                );

                return ['status' => 'dependencia_faltante', 'estudiante_id' => null, 'evento_id' => $eventoId];
            }

            $fragmentJson = $this->encodeJsonObject($dto->toProfileFragment());

            $this->prepareAndExecute(
                "UPDATE estudiantes
                 SET perfil_json = JSON_SET(perfil_json, '$.beneficio_socioeconomico', CAST(:beneficio_json AS JSON))
                 WHERE id = :id",
                [
                    'beneficio_json' => $fragmentJson,
                    'id' => (int) $estudianteId,
                ]
            );

            $estadoEvento = $warnings !== [] ? 'advertencia_adaptacion' : 'integrado';
            $eventoId = $this->recordEvent(
                loteId: $loteId,
                entidadTipo: 'beneficio_socioeconomico',
                claveNatural: $dto->cedula,
                versionContrato: $dto->fuente,
                estado: $estadoEvento,
                motivoError: null,
                payloadRaw: $rawPayload,
                errores: $warnings !== [] ? ['warnings' => $warnings] : null,
            );

            return ['status' => $estadoEvento, 'estudiante_id' => (int) $estudianteId, 'evento_id' => $eventoId];
        });
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @param list<string> $warnings
     * @return array{status: string, periodo_id: ?int, evento_id: int}
     */
    public function upsertPeriodoAcademico(
        int $loteId,
        string $sourceCode,
        PeriodoAcademicoDto $dto,
        array $rawPayload,
        array $warnings = [],
        string $versionContrato = 'ext_registro-v1',
    ): array {
        if (!$this->sourceOfTruthPolicy->isAuthoritativeFor($sourceCode, SourceOfTruthPolicy::DOMAIN_PERIODOS)) {
            return $this->runInTransaction(function () use ($loteId, $sourceCode, $dto, $versionContrato, $rawPayload): array {
                $eventoId = $this->recordEvent(
                    $loteId,
                    'periodo',
                    $dto->codigo,
                    $versionContrato,
                    'omitido_precedencia',
                    'source_of_truth_conflict',
                    $rawPayload,
                    ['source' => $sourceCode]
                );
                $this->recordPrecedenceConflictAudit($sourceCode, 'periodos_academicos', $dto->codigo, $dto->toArray());

                return ['status' => 'omitido_precedencia', 'periodo_id' => null, 'evento_id' => $eventoId];
            });
        }

        return $this->runInTransaction(function () use ($loteId, $dto, $rawPayload, $warnings, $versionContrato): array {
            $this->prepareAndExecute(
                'INSERT INTO periodos_academicos (codigo, nombre, tipo_lapso, fecha_inicio, fecha_fin, activo)
                 VALUES (:codigo, :nombre, :tipo_lapso, :fecha_inicio, :fecha_fin, :activo) AS new_p
                 ON DUPLICATE KEY UPDATE
                    nombre = new_p.nombre,
                    tipo_lapso = new_p.tipo_lapso,
                    fecha_inicio = new_p.fecha_inicio,
                    fecha_fin = new_p.fecha_fin,
                    activo = new_p.activo',
                [
                    'codigo' => $dto->codigo,
                    'nombre' => $dto->nombre,
                    'tipo_lapso' => $dto->tipoLapso,
                    'fecha_inicio' => $dto->fechaInicio,
                    'fecha_fin' => $dto->fechaFin,
                    'activo' => $dto->activo,
                ]
            );

            $periodoId = $this->findPeriodoIdByCodigo($dto->codigo);
            $estadoEvento = $warnings !== [] ? 'advertencia_adaptacion' : 'integrado';
            $eventoId = $this->recordEvent(
                $loteId,
                'periodo',
                $dto->codigo,
                $versionContrato,
                $estadoEvento,
                null,
                $rawPayload,
                $warnings !== [] ? ['warnings' => $warnings] : null
            );

            return ['status' => $estadoEvento, 'periodo_id' => $periodoId, 'evento_id' => $eventoId];
        });
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @param list<string> $warnings
     * @return array{status: string, asignatura_id: ?int, evento_id: int}
     */
    public function upsertAsignatura(
        int $loteId,
        string $sourceCode,
        AsignaturaDto $dto,
        array $rawPayload,
        array $warnings = [],
        string $versionContrato = 'ext_registro-v1',
    ): array {
        if (!$this->sourceOfTruthPolicy->isAuthoritativeFor($sourceCode, SourceOfTruthPolicy::DOMAIN_ASIGNATURAS)) {
            return $this->runInTransaction(function () use ($loteId, $sourceCode, $dto, $versionContrato, $rawPayload): array {
                $eventoId = $this->recordEvent(
                    $loteId,
                    'asignatura',
                    $dto->codigo,
                    $versionContrato,
                    'omitido_precedencia',
                    'source_of_truth_conflict',
                    $rawPayload,
                    ['source' => $sourceCode]
                );
                $this->recordPrecedenceConflictAudit($sourceCode, 'asignaturas', $dto->codigo, $dto->toArray());

                return ['status' => 'omitido_precedencia', 'asignatura_id' => null, 'evento_id' => $eventoId];
            });
        }

        return $this->runInTransaction(function () use ($loteId, $dto, $rawPayload, $warnings, $versionContrato): array {
            $this->prepareAndExecute(
                'INSERT INTO asignaturas (
                    codigo, nombre, descripcion, tipo_unidad, creditos, area_conocimiento, departamento, activa
                ) VALUES (
                    :codigo, :nombre, :descripcion, :tipo_unidad, :creditos, :area_conocimiento, :departamento, :activa
                ) AS new_a
                ON DUPLICATE KEY UPDATE
                    nombre = new_a.nombre,
                    descripcion = new_a.descripcion,
                    tipo_unidad = new_a.tipo_unidad,
                    creditos = new_a.creditos,
                    area_conocimiento = new_a.area_conocimiento,
                    departamento = new_a.departamento,
                    activa = new_a.activa',
                [
                    'codigo' => $dto->codigo,
                    'nombre' => $dto->nombre,
                    'descripcion' => $dto->descripcion,
                    'tipo_unidad' => $dto->tipoUnidad->value,
                    'creditos' => $dto->creditos,
                    'area_conocimiento' => $dto->areaConocimiento,
                    'departamento' => $dto->departamento,
                    'activa' => $dto->activa,
                ]
            );

            $asignaturaId = $this->findAsignaturaIdByCodigo($dto->codigo);
            $estadoEvento = $warnings !== [] ? 'advertencia_adaptacion' : 'integrado';
            $eventoId = $this->recordEvent(
                $loteId,
                'asignatura',
                $dto->codigo,
                $versionContrato,
                $estadoEvento,
                null,
                $rawPayload,
                $warnings !== [] ? ['warnings' => $warnings] : null
            );

            return ['status' => $estadoEvento, 'asignatura_id' => $asignaturaId, 'evento_id' => $eventoId];
        });
    }

    /**
     * Upserts an enrollment for ext_registro, isolating missing dependencies and auditing
     * any attempt to overwrite student identity columns owned by ext_admision.
     *
     * @param array<string, mixed> $rawPayload
     * @param list<string> $warnings
     * @param array<string, mixed>|null $studentOverrideAttempt
     * @return array{status: string, inscripcion_id: ?int, evento_id: int}
     */
    public function upsertInscripcion(
        int $loteId,
        int $sistemaFuenteId,
        string $sourceCode,
        InscripcionDto $dto,
        array $rawPayload,
        array $warnings = [],
        ?array $studentOverrideAttempt = null,
        string $versionContrato = 'ext_registro-v1',
    ): array {
        $naturalKey = sprintf('%s|%s|%s', $dto->cedula, $dto->asignaturaCodigo, $dto->periodoCodigo);

        if (!$this->sourceOfTruthPolicy->canModifyEnrollment($sourceCode)) {
            return $this->runInTransaction(function () use ($loteId, $sourceCode, $naturalKey, $versionContrato, $rawPayload, $dto): array {
                $eventoId = $this->recordEvent(
                    $loteId,
                    'inscripcion',
                    $naturalKey,
                    $versionContrato,
                    'omitido_precedencia',
                    'source_of_truth_conflict',
                    $rawPayload,
                    ['source' => $sourceCode]
                );
                $this->recordPrecedenceConflictAudit($sourceCode, 'inscripciones', $naturalKey, $dto->toArray());

                return ['status' => 'omitido_precedencia', 'inscripcion_id' => null, 'evento_id' => $eventoId];
            });
        }

        return $this->runInTransaction(function () use (
            $loteId,
            $sistemaFuenteId,
            $sourceCode,
            $dto,
            $rawPayload,
            $warnings,
            $studentOverrideAttempt,
            $versionContrato,
            $naturalKey,
        ): array {
            if ($studentOverrideAttempt !== null && $studentOverrideAttempt !== []) {
                $this->recordPrecedenceConflictAudit($sourceCode, 'estudiantes', $dto->cedula, $studentOverrideAttempt);
            }

            $estudianteId = $this->findEstudianteIdByCedula($dto->cedula);
            $asignaturaId = $this->findAsignaturaIdByCodigo($dto->asignaturaCodigo);
            $periodoId = $this->findPeriodoIdByCodigo($dto->periodoCodigo);

            $missing = [];
            if ($estudianteId === null) {
                $missing[] = 'estudiante:' . $dto->cedula;
            }
            if ($asignaturaId === null) {
                $missing[] = 'asignatura:' . $dto->asignaturaCodigo;
            }
            if ($periodoId === null) {
                $missing[] = 'periodo:' . $dto->periodoCodigo;
            }

            if ($missing !== []) {
                $eventoId = $this->recordEvent(
                    $loteId,
                    'inscripcion',
                    $naturalKey,
                    $versionContrato,
                    'dependencia_faltante',
                    'dependencia_faltante',
                    $rawPayload,
                    ['missing_dependencies' => $missing]
                );

                return ['status' => 'dependencia_faltante', 'inscripcion_id' => null, 'evento_id' => $eventoId];
            }

            $this->prepareAndExecute(
                'INSERT INTO inscripciones (
                    estudiante_id, asignatura_id, periodo_id, seccion, intento_numero,
                    modalidad_cursado, estado_inscripcion, fecha_inscripcion, fuente_id
                ) VALUES (
                    :estudiante_id, :asignatura_id, :periodo_id, :seccion, :intento_numero,
                    :modalidad_cursado, :estado_inscripcion, :fecha_inscripcion, :fuente_id
                ) AS new_i
                ON DUPLICATE KEY UPDATE
                    seccion = new_i.seccion,
                    intento_numero = new_i.intento_numero,
                    modalidad_cursado = new_i.modalidad_cursado,
                    estado_inscripcion = new_i.estado_inscripcion,
                    fecha_inscripcion = new_i.fecha_inscripcion,
                    fuente_id = new_i.fuente_id',
                [
                    'estudiante_id' => $estudianteId,
                    'asignatura_id' => $asignaturaId,
                    'periodo_id' => $periodoId,
                    'seccion' => $dto->seccion,
                    'intento_numero' => $dto->intentoNumero,
                    'modalidad_cursado' => $dto->modalidadCursado,
                    'estado_inscripcion' => $dto->estadoInscripcion,
                    'fecha_inscripcion' => $dto->fechaInscripcion,
                    'fuente_id' => $sistemaFuenteId,
                ]
            );

            $inscripcionId = $this->findInscripcionId($estudianteId, $asignaturaId, $periodoId);
            $estadoEvento = $warnings !== [] ? 'advertencia_adaptacion' : 'integrado';
            $eventoId = $this->recordEvent(
                $loteId,
                'inscripcion',
                $naturalKey,
                $versionContrato,
                $estadoEvento,
                null,
                $rawPayload,
                $warnings !== [] ? ['warnings' => $warnings] : null
            );

            return ['status' => $estadoEvento, 'inscripcion_id' => $inscripcionId, 'evento_id' => $eventoId];
        });
    }

    /**
     * Upserts a UNEG grade and records an immutable snapshot in calificacion_historial
     * within the same PDO transaction whenever note, outcome type, or detail JSON changes.
     *
     * @param array<string, mixed> $rawPayload
     * @param list<string> $warnings
     * @return array{status: string, calificacion_id: ?int, version_actual: ?int, history_recorded: bool, evento_id: int}
     */
    public function upsertCalificacion(
        int $loteId,
        int $sistemaFuenteId,
        string $sourceCode,
        CalificacionDto $dto,
        array $rawPayload,
        array $warnings = [],
        string $motivoCambio = 'Rectificación / cierre de calificación',
        string $entidadTipoEvento = 'calificacion',
    ): array {
        $naturalKey = sprintf('%s|%s|%s', $dto->cedula, $dto->asignaturaCodigo, $dto->periodoCodigo);
        $versionContrato = (string) ($dto->detalleEvaluacionJson['fuente_version'] ?? 'ext_lms-v2');

        if (!$this->sourceOfTruthPolicy->canModifyGrade($sourceCode)) {
            return $this->runInTransaction(function () use ($loteId, $sourceCode, $naturalKey, $versionContrato, $rawPayload, $dto, $entidadTipoEvento): array {
                $eventoId = $this->recordEvent(
                    $loteId,
                    $entidadTipoEvento,
                    $naturalKey,
                    $versionContrato,
                    'omitido_precedencia',
                    'source_of_truth_conflict',
                    $rawPayload,
                    ['source' => $sourceCode]
                );
                $this->recordPrecedenceConflictAudit($sourceCode, 'calificaciones', $naturalKey, $dto->toArray());

                return [
                    'status' => 'omitido_precedencia',
                    'calificacion_id' => null,
                    'version_actual' => null,
                    'history_recorded' => false,
                    'evento_id' => $eventoId,
                ];
            });
        }

        return $this->runInTransaction(function () use (
            $loteId,
            $sistemaFuenteId,
            $dto,
            $rawPayload,
            $warnings,
            $motivoCambio,
            $entidadTipoEvento,
            $naturalKey,
            $versionContrato,
        ): array {
            $inscripcionId = $this->findInscripcionIdByNaturalKeys($dto->cedula, $dto->asignaturaCodigo, $dto->periodoCodigo);

            if ($inscripcionId === null) {
                $eventoId = $this->recordEvent(
                    $loteId,
                    $entidadTipoEvento,
                    $naturalKey,
                    $versionContrato,
                    'dependencia_faltante',
                    'dependencia_faltante',
                    $rawPayload,
                    [
                        'missing_dependency' => 'inscripcion',
                        'cedula' => $dto->cedula,
                        'asignatura' => $dto->asignaturaCodigo,
                        'periodo' => $dto->periodoCodigo,
                    ]
                );

                return [
                    'status' => 'dependencia_faltante',
                    'calificacion_id' => null,
                    'version_actual' => null,
                    'history_recorded' => false,
                    'evento_id' => $eventoId,
                ];
            }

            $detalleNormalizado = $this->normalizeCalificacionDetalleJson($dto);
            $detalleJson = $this->encodeJsonObject($detalleNormalizado);
            $estadoEvento = $warnings !== [] ? 'advertencia_adaptacion' : 'integrado';

            $eventoId = $this->recordEvent(
                $loteId,
                $entidadTipoEvento,
                $naturalKey,
                $versionContrato,
                $estadoEvento,
                null,
                $rawPayload,
                $warnings !== [] ? ['warnings' => $warnings] : null
            );

            $alertas = $detalleNormalizado['alertas_reglamentarias'] ?? [];

            $existingStmt = $this->prepareAndExecute(
                'SELECT id, nota_definitiva, tipo_resultado, detalle_evaluacion_json, version_actual
                 FROM calificaciones
                 WHERE inscripcion_id = :inscripcion_id
                 LIMIT 1
                 FOR UPDATE',
                ['inscripcion_id' => $inscripcionId]
            );
            $existing = $existingStmt->fetch();

            if (!is_array($existing)) {
                if (is_array($alertas) && $alertas !== []) {
                    $this->recordRegulatoryAlertAudit($naturalKey, $alertas);
                }

                $this->prepareAndExecute(
                    'INSERT INTO calificaciones (
                        inscripcion_id, nota_definitiva, nota_porcentual, tipo_resultado,
                        escala_origen, estado_aprobacion, porcentaje_asistencia, version_actual,
                        detalle_evaluacion_json, fuente_id
                    ) VALUES (
                        :inscripcion_id, :nota_definitiva, :nota_porcentual, :tipo_resultado,
                        :escala_origen, :estado_aprobacion, :porcentaje_asistencia, 1,
                        :detalle_evaluacion_json, :fuente_id
                    )',
                    [
                        'inscripcion_id' => $inscripcionId,
                        'nota_definitiva' => $dto->notaDefinitiva,
                        'nota_porcentual' => $dto->notaPorcentual !== null ? number_format($dto->notaPorcentual, 2, '.', '') : null,
                        'tipo_resultado' => $dto->tipoResultado->value,
                        'escala_origen' => $dto->escalaOrigen->value,
                        'estado_aprobacion' => $dto->estadoAprobacion->value,
                        'porcentaje_asistencia' => $dto->porcentajeAsistencia !== null ? number_format($dto->porcentajeAsistencia, 2, '.', '') : null,
                        'detalle_evaluacion_json' => $detalleJson,
                        'fuente_id' => $sistemaFuenteId,
                    ]
                );

                return [
                    'status' => $estadoEvento,
                    'calificacion_id' => (int) $this->pdo->lastInsertId(),
                    'version_actual' => 1,
                    'history_recorded' => false,
                    'evento_id' => $eventoId,
                ];
            }

            $calificacionId = (int) $existing['id'];
            $prevNota = $existing['nota_definitiva'] !== null ? (int) $existing['nota_definitiva'] : null;
            $prevTipo = (string) $existing['tipo_resultado'];
            $prevDetalleArr = $this->decodeJsonObject((string) $existing['detalle_evaluacion_json']);
            $currentVersion = (int) $existing['version_actual'];

            $hasChanged = $prevNota !== $dto->notaDefinitiva
                || $prevTipo !== $dto->tipoResultado->value
                || $this->canonicalJsonHash($prevDetalleArr) !== $this->canonicalJsonHash($detalleNormalizado);

            if (!$hasChanged) {
                return [
                    'status' => $estadoEvento,
                    'calificacion_id' => $calificacionId,
                    'version_actual' => $currentVersion,
                    'history_recorded' => false,
                    'evento_id' => $eventoId,
                ];
            }

            if (is_array($alertas) && $alertas !== []) {
                $this->recordRegulatoryAlertAudit($naturalKey, $alertas);
            }

            $nextVersion = $currentVersion + 1;

            $this->prepareAndExecute(
                'INSERT INTO calificacion_historial (
                    calificacion_id, version_numero, nota_anterior, tipo_resultado_anterior,
                    nota_nueva, tipo_resultado_nueva, detalle_anterior_json, motivo, evento_id
                ) VALUES (
                    :calificacion_id, :version_numero, :nota_anterior, :tipo_resultado_anterior,
                    :nota_nueva, :tipo_resultado_nueva, :detalle_anterior_json, :motivo, :evento_id
                )',
                [
                    'calificacion_id' => $calificacionId,
                    'version_numero' => $currentVersion,
                    'nota_anterior' => $prevNota,
                    'tipo_resultado_anterior' => $prevTipo,
                    'nota_nueva' => $dto->notaDefinitiva,
                    'tipo_resultado_nueva' => $dto->tipoResultado->value,
                    'detalle_anterior_json' => $this->encodeJsonObject($prevDetalleArr),
                    'motivo' => substr($motivoCambio, 0, 255),
                    'evento_id' => $eventoId,
                ]
            );

            $this->prepareAndExecute(
                'UPDATE calificaciones
                 SET nota_definitiva = :nota_definitiva,
                     nota_porcentual = :nota_porcentual,
                     tipo_resultado = :tipo_resultado,
                     escala_origen = :escala_origen,
                     estado_aprobacion = :estado_aprobacion,
                     porcentaje_asistencia = :porcentaje_asistencia,
                     version_actual = :version_actual,
                     detalle_evaluacion_json = :detalle_evaluacion_json,
                     fuente_id = :fuente_id
                 WHERE id = :id',
                [
                    'nota_definitiva' => $dto->notaDefinitiva,
                    'nota_porcentual' => $dto->notaPorcentual !== null ? number_format($dto->notaPorcentual, 2, '.', '') : null,
                    'tipo_resultado' => $dto->tipoResultado->value,
                    'escala_origen' => $dto->escalaOrigen->value,
                    'estado_aprobacion' => $dto->estadoAprobacion->value,
                    'porcentaje_asistencia' => $dto->porcentajeAsistencia !== null ? number_format($dto->porcentajeAsistencia, 2, '.', '') : null,
                    'version_actual' => $nextVersion,
                    'detalle_evaluacion_json' => $detalleJson,
                    'fuente_id' => $sistemaFuenteId,
                    'id' => $calificacionId,
                ]
            );

            return [
                'status' => $estadoEvento,
                'calificacion_id' => $calificacionId,
                'version_actual' => $nextVersion,
                'history_recorded' => true,
                'evento_id' => $eventoId,
            ];
        });
    }

    /**
     * Processes a batch of raw records isolating adaptation errors and missing dependencies
     * per item without aborting valid records in the same batch.
     *
     * @param iterable<int, array<string, mixed>> $items
     * @param callable(array<string, mixed>): string $itemProcessor
     * @return array{estado_lote: string, total_recibidos: int, total_integrados: int, total_advertencias: int, total_errores: int}
     */
    public function processBatchItems(
        int $loteId,
        string $versionContrato,
        string $entidadTipo,
        iterable $items,
        callable $itemProcessor,
    ): array {
        $this->assertInWhitelist($entidadTipo, self::ALLOWED_ENTITY_TYPES, 'entidad_tipo');

        $totalRecibidos = 0;
        $totalIntegrados = 0;
        $totalAdvertencias = 0;
        $totalErrores = 0;

        foreach ($items as $item) {
            $totalRecibidos++;
            $claveNatural = (string) ($item['clave_natural'] ?? ('item-' . $totalRecibidos));
            $rawPayload = is_array($item['raw'] ?? null) ? $item['raw'] : $item;

            try {
                $itemState = $this->runInTransaction(static fn (): string => $itemProcessor($item));

                match ($itemState) {
                    'integrado' => $totalIntegrados++,
                    'advertencia_adaptacion', 'omitido_precedencia' => $totalAdvertencias++,
                    default => $totalErrores++,
                };
            } catch (AdaptationException $exception) {
                $totalErrores++;
                $this->recordEvent(
                    loteId: $loteId,
                    entidadTipo: $entidadTipo,
                    claveNatural: $claveNatural,
                    versionContrato: $versionContrato,
                    estado: 'error_adaptacion',
                    motivoError: $exception->getReasonCode(),
                    payloadRaw: $rawPayload,
                    errores: [
                        'message' => $exception->getMessage(),
                        'details' => $exception->getDetails(),
                    ],
                );
            } catch (Throwable $exception) {
                $totalErrores++;
                $this->recordEvent(
                    loteId: $loteId,
                    entidadTipo: $entidadTipo,
                    claveNatural: $claveNatural,
                    versionContrato: $versionContrato,
                    estado: 'error_adaptacion',
                    motivoError: 'unexpected_item_error',
                    payloadRaw: $rawPayload,
                    errores: ['message' => $exception->getMessage()],
                );
            }
        }

        $estadoLote = $this->finishBatch($loteId, $totalRecibidos, $totalIntegrados, $totalAdvertencias, $totalErrores);

        return [
            'estado_lote' => $estadoLote,
            'total_recibidos' => $totalRecibidos,
            'total_integrados' => $totalIntegrados,
            'total_advertencias' => $totalAdvertencias,
            'total_errores' => $totalErrores,
        ];
    }

    private function findEstudianteIdByCedula(string $cedula): ?int
    {
        $id = $this->prepareAndExecute(
            'SELECT id FROM estudiantes WHERE cedula = :cedula LIMIT 1',
            ['cedula' => $cedula]
        )->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    private function findAsignaturaIdByCodigo(string $codigo): ?int
    {
        $id = $this->prepareAndExecute(
            'SELECT id FROM asignaturas WHERE codigo = :codigo LIMIT 1',
            ['codigo' => $codigo]
        )->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    private function findPeriodoIdByCodigo(string $codigo): ?int
    {
        $id = $this->prepareAndExecute(
            'SELECT id FROM periodos_academicos WHERE codigo = :codigo LIMIT 1',
            ['codigo' => $codigo]
        )->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    private function findInscripcionId(int $estudianteId, int $asignaturaId, int $periodoId): ?int
    {
        $id = $this->prepareAndExecute(
            'SELECT id FROM inscripciones
             WHERE estudiante_id = :est AND asignatura_id = :asig AND periodo_id = :per
             LIMIT 1',
            ['est' => $estudianteId, 'asig' => $asignaturaId, 'per' => $periodoId]
        )->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    private function findInscripcionIdByNaturalKeys(
        string $cedula,
        string $asignaturaCodigo,
        string $periodoCodigo,
    ): ?int {
        $id = $this->prepareAndExecute(
            'SELECT i.id
             FROM inscripciones i
             INNER JOIN estudiantes e ON e.id = i.estudiante_id
             INNER JOIN asignaturas a ON a.id = i.asignatura_id
             INNER JOIN periodos_academicos p ON p.id = i.periodo_id
             WHERE e.cedula = :cedula
               AND a.codigo = :asignatura_codigo
               AND p.codigo = :periodo_codigo
             LIMIT 1',
            [
                'cedula' => $cedula,
                'asignatura_codigo' => $asignaturaCodigo,
                'periodo_codigo' => $periodoCodigo,
            ]
        )->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    private function recordPrecedenceConflictAudit(
        string $sourceCode,
        string $entity,
        string $referenceId,
        array $attemptedPayload,
    ): void {
        $this->prepareAndExecute(
            'INSERT INTO auditoria_eventos (accion, entidad, referencia_id, detalle_json)
             VALUES (:accion, :entidad, :referencia_id, :detalle_json)',
            [
                'accion' => 'source_of_truth_conflict',
                'entidad' => $entity,
                'referencia_id' => substr($referenceId, 0, 120),
                'detalle_json' => $this->encodeJsonObject([
                    'source' => $sourceCode,
                    'attempted_fields' => $attemptedPayload,
                ]),
            ]
        );
    }

    /**
     * @param list<mixed> $alertas
     */
    private function recordRegulatoryAlertAudit(string $referenceId, array $alertas): void
    {
        $this->prepareAndExecute(
            'INSERT INTO auditoria_eventos (accion, entidad, referencia_id, detalle_json)
             VALUES (:accion, :entidad, :referencia_id, :detalle_json)',
            [
                'accion' => 'alerta_reglamentaria',
                'entidad' => 'calificaciones',
                'referencia_id' => substr($referenceId, 0, 120),
                'detalle_json' => $this->encodeJsonObject(['alertas' => $alertas]),
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizePerfilJson(EstudianteDto $dto): array
    {
        $perfil = $dto->perfilJson;
        $perfil['schema_version'] = (string) ($perfil['schema_version'] ?? '1.0');
        $perfil['fuente_version'] = (string) ($perfil['fuente_version'] ?? $dto->fuenteVersion);

        return $perfil;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeCalificacionDetalleJson(CalificacionDto $dto): array
    {
        $detalle = $dto->detalleEvaluacionJson;
        $detalle['schema_version'] = (string) ($detalle['schema_version'] ?? '1.0');
        $detalle['escala_origen'] = (string) ($detalle['escala_origen'] ?? $dto->escalaOrigen->value);
        $detalle['tipo_resultado'] = (string) ($detalle['tipo_resultado'] ?? $dto->tipoResultado->value);
        if (!isset($detalle['competencias']) || !is_array($detalle['competencias'])) {
            $detalle['competencias'] = [];
        }

        return $detalle;
    }

    private function resolveBatchState(
        int $totalRecibidos,
        int $totalIntegrados,
        int $totalAdvertencias,
        int $totalErrores,
    ): string {
        if ($totalRecibidos > 0 && $totalIntegrados === 0 && $totalAdvertencias === 0 && $totalErrores > 0) {
            return 'fallido';
        }
        if ($totalErrores > 0) {
            return 'parcial_con_errores';
        }
        if ($totalAdvertencias > 0) {
            return 'completado_con_advertencias';
        }

        return 'completado';
    }
}
