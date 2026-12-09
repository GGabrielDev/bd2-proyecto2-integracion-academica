<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Ingestion;

use App\Domain\Model\AsignaturaDto;
use App\Domain\Model\InscripcionDto;
use App\Domain\Model\PeriodoAcademicoDto;
use App\Domain\Policy\SourceOfTruthPolicy;
use App\Infrastructure\Persistence\AbstractPdoRepository;
use PDO;

/**
 * Native PDO reconciler for ext_registro academic terms, curriculum subjects, and enrollments.
 */
final class PdoRegistroReconciler extends AbstractPdoRepository
{
    public function __construct(
        PDO $pdo,
        private readonly SourceOfTruthPolicy $sourceOfTruthPolicy,
        private readonly PdoBatchEventStore $batchStore,
        private readonly PdoEstudianteReconciler $estudianteReconciler,
    ) {
        parent::__construct($pdo);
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
                $eventoId = $this->batchStore->recordEvent(
                    $loteId,
                    'periodo',
                    $dto->codigo,
                    $versionContrato,
                    'omitido_precedencia',
                    'source_of_truth_conflict',
                    $rawPayload,
                    ['source' => $sourceCode]
                );
                $this->batchStore->recordPrecedenceConflictAudit($sourceCode, 'periodos_academicos', $dto->codigo, $dto->toArray());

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
            $eventoId = $this->batchStore->recordEvent(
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
                $eventoId = $this->batchStore->recordEvent(
                    $loteId,
                    'asignatura',
                    $dto->codigo,
                    $versionContrato,
                    'omitido_precedencia',
                    'source_of_truth_conflict',
                    $rawPayload,
                    ['source' => $sourceCode]
                );
                $this->batchStore->recordPrecedenceConflictAudit($sourceCode, 'asignaturas', $dto->codigo, $dto->toArray());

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
            $eventoId = $this->batchStore->recordEvent(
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
                $eventoId = $this->batchStore->recordEvent(
                    $loteId,
                    'inscripcion',
                    $naturalKey,
                    $versionContrato,
                    'omitido_precedencia',
                    'source_of_truth_conflict',
                    $rawPayload,
                    ['source' => $sourceCode]
                );
                $this->batchStore->recordPrecedenceConflictAudit($sourceCode, 'inscripciones', $naturalKey, $dto->toArray());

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
                $this->batchStore->recordPrecedenceConflictAudit($sourceCode, 'estudiantes', $dto->cedula, $studentOverrideAttempt);
            }

            $estudianteId = $this->estudianteReconciler->findEstudianteIdByCedula($dto->cedula);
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
                $eventoId = $this->batchStore->recordEvent(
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
            $eventoId = $this->batchStore->recordEvent(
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
}
