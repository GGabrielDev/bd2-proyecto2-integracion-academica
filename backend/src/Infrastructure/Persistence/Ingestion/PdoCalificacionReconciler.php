<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Ingestion;

use App\Domain\Model\CalificacionDto;
use App\Domain\Policy\SourceOfTruthPolicy;
use App\Infrastructure\Persistence\AbstractPdoRepository;
use PDO;

/**
 * Native PDO reconciler for UNEG grades (ext_lms) with transactional
 * immutable history tracking in calificacion_historial.
 */
final class PdoCalificacionReconciler extends AbstractPdoRepository
{
    public function __construct(
        PDO $pdo,
        private readonly SourceOfTruthPolicy $sourceOfTruthPolicy,
        private readonly PdoBatchEventStore $batchStore,
    ) {
        parent::__construct($pdo);
    }

    /**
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
                $eventoId = $this->batchStore->recordEvent(
                    $loteId,
                    $entidadTipoEvento,
                    $naturalKey,
                    $versionContrato,
                    'omitido_precedencia',
                    'source_of_truth_conflict',
                    $rawPayload,
                    ['source' => $sourceCode]
                );
                $this->batchStore->recordPrecedenceConflictAudit($sourceCode, 'calificaciones', $naturalKey, $dto->toArray());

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
                $eventoId = $this->batchStore->recordEvent(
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

            $eventoId = $this->batchStore->recordEvent(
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
                    $this->batchStore->recordRegulatoryAlertAudit($naturalKey, $alertas);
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
                $this->batchStore->recordRegulatoryAlertAudit($naturalKey, $alertas);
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
}
