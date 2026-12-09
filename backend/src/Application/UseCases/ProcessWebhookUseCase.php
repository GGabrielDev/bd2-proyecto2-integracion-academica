<?php

declare(strict_types=1);

namespace App\Application\UseCases;

use App\Application\Adapters\ExtAdmisionAdapter;
use App\Application\Adapters\ExtBienestarAdapter;
use App\Application\Adapters\ExtLmsJsonAdapter;
use App\Application\Adapters\ExtRegistroAdapter;
use App\Domain\Exception\AdaptationException;
use App\Domain\Model\FuenteExterna;
use App\Infrastructure\Persistence\Ingestion\PdoBatchEventStore;
use App\Infrastructure\Persistence\PdoIngestionRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Processes direct push webhook ingestion payloads for any of the 4 external sources.
 * Single-record adaptation failures record error_adaptacion without mutating academic tables and return HTTP 422.
 */
final class ProcessWebhookUseCase
{
    public function __construct(
        private readonly PdoIngestionRepository $ingestionRepo,
        private readonly ExtAdmisionAdapter $admisionAdapter,
        private readonly ExtBienestarAdapter $bienestarAdapter,
        private readonly ExtRegistroAdapter $registroAdapter,
        private readonly ExtLmsJsonAdapter $lmsJsonAdapter,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function execute(string $sourceCode, array $payload): array
    {
        $fuenteEnum = FuenteExterna::tryFrom($sourceCode);
        if ($fuenteEnum === null) {
            throw AdaptationException::invalidStructure(
                source: $sourceCode,
                reasonCode: 'unknown_source',
                message: sprintf('Fuente desconocida para webhook: "%s".', $sourceCode),
            );
        }

        $fuente = $this->ingestionRepo->findFuenteByCodigo($sourceCode);
        if ($fuente === null) {
            throw AdaptationException::invalidStructure(
                source: $sourceCode,
                reasonCode: 'source_unavailable',
                message: sprintf('Fuente "%s" no registrada en sistemas_fuente.', $sourceCode),
            );
        }

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $isBatch = isset($payload['items']) && is_array($payload['items']);
        $items = $isBatch ? array_values($payload['items']) : [$payload];
        $versionContrato = (string) ($payload['source_version'] ?? ($sourceCode . '-' . ($fuente['version_activa'] ?? 'v1')));

        $loteId = $this->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], $versionContrato, count($items));

        if (!$isBatch) {
            return $this->processSingle($fuenteEnum, (int) $fuente['id'], $loteId, $uuidLote, $versionContrato, $payload);
        }

        $entidadTipo = match ($fuenteEnum) {
            FuenteExterna::EXT_ADMISION => 'estudiante',
            FuenteExterna::EXT_BIENESTAR => 'beneficio_socioeconomico',
            FuenteExterna::EXT_REGISTRO => 'inscripcion',
            FuenteExterna::EXT_LMS => 'calificacion',
        };

        $batchItems = [];
        foreach ($items as $idx => $item) {
            $arr = is_array($item) ? $item : ['invalid_item' => $item];
            $batchItems[] = [
                'clave_natural' => $this->resolveNaturalKey($fuenteEnum, $arr, $idx + 1),
                'raw' => $arr,
            ];
        }

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            $versionContrato,
            $entidadTipo,
            $batchItems,
            function (array $entry) use ($fuenteEnum, $fuente, $loteId): string {
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $res = $this->adaptAndPersistSingle($fuenteEnum, (int) $fuente['id'], $loteId, $raw);

                return (string) $res['status'];
            },
        );

        if (($summary['estado_lote'] ?? '') === 'fallido') {
            throw AdaptationException::invalidStructure(
                source: $versionContrato,
                reasonCode: 'batch_total_adaptation_failure',
                message: sprintf('Todos los registros del lote webhook de %s fallaron la adaptación.', $sourceCode),
                extraDetails: array_merge(['lote_uuid' => $uuidLote], $summary),
            );
        }

        return array_merge([
            'sistema_fuente' => $sourceCode,
            'lote_id' => $loteId,
            'lote_uuid' => $uuidLote,
        ], $summary);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function processSingle(
        FuenteExterna $fuenteEnum,
        int $sistemaFuenteId,
        int $loteId,
        string $uuidLote,
        string $versionContrato,
        array $payload,
    ): array {
        $entidadTipo = match ($fuenteEnum) {
            FuenteExterna::EXT_ADMISION => 'estudiante',
            FuenteExterna::EXT_BIENESTAR => 'beneficio_socioeconomico',
            FuenteExterna::EXT_REGISTRO => 'inscripcion',
            FuenteExterna::EXT_LMS => 'calificacion',
        };
        $claveNatural = $this->resolveNaturalKey($fuenteEnum, $payload, 1);

        try {
            $result = $this->adaptAndPersistSingle($fuenteEnum, $sistemaFuenteId, $loteId, $payload);
        } catch (AdaptationException $exception) {
            $this->logger->error(sprintf('Error de adaptación en webhook %s', $fuenteEnum->value), [
                'lote_uuid' => $uuidLote,
                'clave_natural' => $claveNatural,
                'details' => $exception->getDetails(),
            ]);

            $this->ingestionRepo->recordEvent(
                $loteId,
                $entidadTipo,
                $claveNatural,
                $versionContrato,
                'error_adaptacion',
                $exception->getReasonCode(),
                $payload,
                [
                    'message' => $exception->getMessage(),
                    'details' => $exception->getDetails(),
                ],
            );
            $this->ingestionRepo->finishBatch($loteId, 1, 0, 0, 1, 'fallido');

            throw new AdaptationException(
                $exception->getMessage(),
                $exception->getReasonCode(),
                array_merge($exception->getDetails(), ['lote_uuid' => $uuidLote, 'estado_lote' => 'fallido']),
            );
        } catch (Throwable $exception) {
            $this->logger->error('Error inesperado en webhook de ingesta.', [
                'source' => $sourceCode,
                'lote_uuid' => $uuidLote,
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            $this->ingestionRepo->recordEvent(
                $loteId,
                $entidadTipo,
                $claveNatural,
                $versionContrato,
                'error_adaptacion',
                'unexpected_error',
                $payload,
                PdoBatchEventStore::sanitizeUnexpectedErrorDetails(
                    $exception,
                    'unexpected_error',
                    'Error interno al procesar el webhook.',
                ),
            );
            $this->ingestionRepo->finishBatch($loteId, 1, 0, 0, 1, 'fallido');

            throw $exception;
        }

        $status = (string) $result['status'];
        $integrados = $status === 'integrado' ? 1 : 0;
        $advertencias = in_array($status, ['advertencia_adaptacion', 'omitido_precedencia'], true) ? 1 : 0;
        $errores = $status === 'dependencia_faltante' ? 1 : 0;

        $estadoLote = $this->ingestionRepo->finishBatch($loteId, 1, $integrados, $advertencias, $errores);

        return array_merge([
            'sistema_fuente' => $fuenteEnum->value,
            'lote_id' => $loteId,
            'lote_uuid' => $uuidLote,
            'estado_lote' => $estadoLote,
        ], $result);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function adaptAndPersistSingle(
        FuenteExterna $fuenteEnum,
        int $sistemaFuenteId,
        int $loteId,
        array $payload,
    ): array {
        return match ($fuenteEnum) {
            FuenteExterna::EXT_ADMISION => $this->persistAdmision($sistemaFuenteId, $loteId, $payload),
            FuenteExterna::EXT_BIENESTAR => $this->persistBienestar($loteId, $payload),
            FuenteExterna::EXT_REGISTRO => $this->persistRegistro($sistemaFuenteId, $loteId, $payload),
            FuenteExterna::EXT_LMS => $this->persistLms($sistemaFuenteId, $loteId, $payload),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function persistAdmision(int $sistemaFuenteId, int $loteId, array $payload): array
    {
        $adapted = $this->admisionAdapter->adapt($payload);
        $dto = CanonicalDtoHydrator::toEstudianteDto($adapted->canonicalData);

        return $this->ingestionRepo->upsertEstudiante($loteId, $sistemaFuenteId, 'ext_admision', $dto, $payload, $adapted->warnings);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function persistBienestar(int $loteId, array $payload): array
    {
        $adapted = $this->bienestarAdapter->adapt($payload);
        $dto = CanonicalDtoHydrator::toBeneficioDto($adapted->canonicalData);

        return $this->ingestionRepo->enrichBeneficioSocioeconomico($loteId, 'ext_bienestar', $dto, $payload, $adapted->warnings);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function persistRegistro(int $sistemaFuenteId, int $loteId, array $payload): array
    {
        $overrideAttempt = is_array($payload['student_override_attempt'] ?? null) ? $payload['student_override_attempt'] : null;
        $clean = $payload;
        unset($clean['student_override_attempt']);

        $adapted = $this->registroAdapter->adapt($clean);
        $dto = CanonicalDtoHydrator::toInscripcionDto($adapted->canonicalData);

        return $this->ingestionRepo->upsertInscripcion($loteId, $sistemaFuenteId, 'ext_registro', $dto, $payload, $adapted->warnings, $overrideAttempt);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function persistLms(int $sistemaFuenteId, int $loteId, array $payload): array
    {
        $versionHint = is_string($payload['source_version'] ?? null) ? $payload['source_version'] : '';
        $adapted = $this->lmsJsonAdapter->adapt($payload, $versionHint);
        $dto = CanonicalDtoHydrator::toCalificacionDto($adapted->canonicalData);

        return $this->ingestionRepo->upsertCalificacion($loteId, $sistemaFuenteId, 'ext_lms', $dto, $payload, $adapted->warnings);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveNaturalKey(FuenteExterna $fuenteEnum, array $payload, int $index): string
    {
        return match ($fuenteEnum) {
            FuenteExterna::EXT_ADMISION => trim((string) ($payload['student_dni'] ?? 'webhook-' . $index)) ?: 'webhook-' . $index,
            FuenteExterna::EXT_BIENESTAR => trim((string) ($payload['citizen_id'] ?? 'webhook-' . $index)) ?: 'webhook-' . $index,
            FuenteExterna::EXT_REGISTRO => trim((string) ($payload['student_dni'] ?? 'webhook-' . $index)) . '|' . trim((string) ($payload['course_code'] ?? '')),
            FuenteExterna::EXT_LMS => trim((string) (($payload['student_dni'] ?? null) ?: ($payload['learner']['dni'] ?? 'webhook-' . $index))) ?: 'webhook-' . $index,
        };
    }
}
