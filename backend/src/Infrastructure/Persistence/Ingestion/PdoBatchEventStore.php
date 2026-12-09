<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Ingestion;

use App\Domain\Exception\AdaptationException;
use App\Domain\Model\EntidadIngesta;
use App\Domain\Model\EstadoEventoIngesta;
use App\Domain\Model\EstadoLoteIngesta;
use App\Infrastructure\Persistence\AbstractPdoRepository;
use Throwable;

/**
 * Native PDO store for ingestion batches, raw event logs, batch isolation, and audit events.
 */
final class PdoBatchEventStore extends AbstractPdoRepository
{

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
            ? $this->assertInWhitelist($estadoLote, EstadoLoteIngesta::values(), 'estado_lote')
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
        $this->assertInWhitelist($entidadTipo, EntidadIngesta::values(), 'entidad_tipo');
        $this->assertInWhitelist($estado, EstadoEventoIngesta::values(), 'estado');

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
        $this->assertInWhitelist($entidadTipo, EntidadIngesta::values(), 'entidad_tipo');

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
                error_log(sprintf('[uneg-ingesta] unexpected_item_error (%s|%s): %s', $entidadTipo, $claveNatural, $exception->getMessage()));
                $this->recordEvent(
                    loteId: $loteId,
                    entidadTipo: $entidadTipo,
                    claveNatural: $claveNatural,
                    versionContrato: $versionContrato,
                    estado: 'error_adaptacion',
                    motivoError: 'unexpected_item_error',
                    payloadRaw: $rawPayload,
                    errores: self::sanitizeUnexpectedErrorDetails(
                        $exception,
                        'unexpected_item_error',
                        'Error interno al procesar el registro durante la reconciliación.',
                    ),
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

    /**
     * @param array<string, mixed> $attemptedPayload
     */
    public function recordPrecedenceConflictAudit(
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
    public function recordRegulatoryAlertAudit(string $referenceId, array $alertas): void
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

    /**
     * Records a Source-of-Truth precedence rejection event and corresponding audit entry in one transaction.
     *
     * @param array<string, mixed> $rawPayload
     * @param array<string, mixed> $attemptedFields
     * @param array<string, mixed> $errores
     */
    public function recordPrecedenceConflict(
        int $loteId,
        string $entidadTipo,
        string $claveNatural,
        string $versionContrato,
        string $sourceCode,
        string $auditEntity,
        array $rawPayload,
        array $attemptedFields,
        array $errores = [],
    ): int {
        return $this->runInTransaction(function () use (
            $loteId,
            $entidadTipo,
            $claveNatural,
            $versionContrato,
            $sourceCode,
            $auditEntity,
            $rawPayload,
            $attemptedFields,
            $errores,
        ): int {
            $eventoId = $this->recordEvent(
                loteId: $loteId,
                entidadTipo: $entidadTipo,
                claveNatural: $claveNatural,
                versionContrato: $versionContrato,
                estado: 'omitido_precedencia',
                motivoError: 'source_of_truth_conflict',
                payloadRaw: $rawPayload,
                errores: $errores !== [] ? $errores : ['source' => $sourceCode],
            );
            $this->recordPrecedenceConflictAudit($sourceCode, $auditEntity, $claveNatural, $attemptedFields);

            return $eventoId;
        });
    }

    /**
     * Builds a sanitized error payload for ingesta_eventos.errores_json without leaking SQL or server paths.
     *
     * @return array{reason: string, message: string, exception_class: string}
     */
    public static function sanitizeUnexpectedErrorDetails(
        Throwable $exception,
        string $reasonCode,
        string $safeMessage,
    ): array {
        return [
            'reason' => $reasonCode,
            'message' => $safeMessage,
            'exception_class' => $exception::class,
        ];
    }
}
