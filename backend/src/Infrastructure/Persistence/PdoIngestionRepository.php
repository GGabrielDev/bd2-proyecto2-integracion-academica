<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Model\AsignaturaDto;
use App\Domain\Model\BeneficioSocioeconomicoDto;
use App\Domain\Model\CalificacionDto;
use App\Domain\Model\EstudianteDto;
use App\Domain\Model\InscripcionDto;
use App\Domain\Model\PeriodoAcademicoDto;
use App\Domain\Policy\SourceOfTruthPolicy;
use App\Infrastructure\Persistence\Ingestion\PdoBatchEventStore;
use App\Infrastructure\Persistence\Ingestion\PdoCalificacionReconciler;
use App\Infrastructure\Persistence\Ingestion\PdoEstudianteReconciler;
use App\Infrastructure\Persistence\Ingestion\PdoRegistroReconciler;
use PDO;

/**
 * Native PDO ingestion repository coordinating batch/event tracking and
 * domain-specific Source of Truth reconcilers.
 */
final class PdoIngestionRepository extends AbstractPdoRepository
{
    private readonly PdoBatchEventStore $batchStore;
    private readonly PdoEstudianteReconciler $estudianteReconciler;
    private readonly PdoRegistroReconciler $registroReconciler;
    private readonly PdoCalificacionReconciler $calificacionReconciler;

    public function __construct(
        PDO $pdo,
        SourceOfTruthPolicy $sourceOfTruthPolicy = new SourceOfTruthPolicy(),
    ) {
        parent::__construct($pdo);
        $this->batchStore = new PdoBatchEventStore($pdo);
        $this->estudianteReconciler = new PdoEstudianteReconciler($pdo, $sourceOfTruthPolicy, $this->batchStore);
        $this->registroReconciler = new PdoRegistroReconciler($pdo, $sourceOfTruthPolicy, $this->batchStore, $this->estudianteReconciler);
        $this->calificacionReconciler = new PdoCalificacionReconciler($pdo, $sourceOfTruthPolicy, $this->batchStore);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findFuenteByCodigo(string $codigo): ?array
    {
        return $this->batchStore->findFuenteByCodigo($codigo);
    }

    public function beginBatch(
        string $uuidLote,
        int $sistemaFuenteId,
        string $versionContrato,
        int $totalRecibidos = 0,
    ): int {
        return $this->batchStore->beginBatch($uuidLote, $sistemaFuenteId, $versionContrato, $totalRecibidos);
    }

    public function attachBatchSnapshot(
        int $loteId,
        int $almacenamientoId,
        string $storageKey,
        string $sha256,
    ): void {
        $this->batchStore->attachBatchSnapshot($loteId, $almacenamientoId, $storageKey, $sha256);
    }

    public function finishBatch(
        int $loteId,
        int $totalRecibidos,
        int $totalIntegrados,
        int $totalAdvertencias,
        int $totalErrores,
        ?string $estadoLote = null,
    ): string {
        return $this->batchStore->finishBatch(
            $loteId,
            $totalRecibidos,
            $totalIntegrados,
            $totalAdvertencias,
            $totalErrores,
            $estadoLote,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBatchByUuid(string $uuidLote): ?array
    {
        return $this->batchStore->findBatchByUuid($uuidLote);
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
        return $this->batchStore->recordEvent(
            $loteId,
            $entidadTipo,
            $claveNatural,
            $versionContrato,
            $estado,
            $motivoError,
            $payloadRaw,
            $errores,
        );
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
        return $this->estudianteReconciler->upsertEstudiante(
            $loteId,
            $sistemaFuenteId,
            $sourceCode,
            $dto,
            $rawPayload,
            $warnings,
        );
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
        return $this->estudianteReconciler->enrichBeneficioSocioeconomico(
            $loteId,
            $sourceCode,
            $dto,
            $rawPayload,
            $warnings,
        );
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
        return $this->registroReconciler->upsertPeriodoAcademico(
            $loteId,
            $sourceCode,
            $dto,
            $rawPayload,
            $warnings,
            $versionContrato,
        );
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
        return $this->registroReconciler->upsertAsignatura(
            $loteId,
            $sourceCode,
            $dto,
            $rawPayload,
            $warnings,
            $versionContrato,
        );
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
        return $this->registroReconciler->upsertInscripcion(
            $loteId,
            $sistemaFuenteId,
            $sourceCode,
            $dto,
            $rawPayload,
            $warnings,
            $studentOverrideAttempt,
            $versionContrato,
        );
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
        return $this->calificacionReconciler->upsertCalificacion(
            $loteId,
            $sistemaFuenteId,
            $sourceCode,
            $dto,
            $rawPayload,
            $warnings,
            $motivoCambio,
            $entidadTipoEvento,
        );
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
        return $this->batchStore->processBatchItems(
            $loteId,
            $versionContrato,
            $entidadTipo,
            $items,
            $itemProcessor,
        );
    }
}
