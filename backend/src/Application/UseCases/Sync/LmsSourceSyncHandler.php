<?php

declare(strict_types=1);

namespace App\Application\UseCases\Sync;

use App\Application\Adapters\ExtLmsJsonAdapter;
use App\Application\Adapters\ExtLmsXmlAdapter;
use App\Application\UseCases\CanonicalDtoHydrator;
use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\XmlSecurityException;
use App\Infrastructure\Persistence\Ingestion\PdoBatchEventStore;
use Throwable;

/**
 * Synchronizes ext_lms grade payloads (JSON v1/v2 and external XML) into UNEG grades.
 */
final class LmsSourceSyncHandler
{
    public function __construct(
        private readonly SourceSyncContext $context,
        private readonly ExtLmsJsonAdapter $jsonAdapter,
        private readonly ExtLmsXmlAdapter $xmlAdapter,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function sync(SourceSyncTarget $target, array $options): array
    {
        $format = strtolower(trim((string) ($options['format'] ?? 'json')));
        $version = strtolower(trim((string) ($options['version'] ?? ($target->fuente['version_activa'] ?? 'v2'))));

        if ($format === 'xml' || $version === 'xml') {
            return $this->syncXml($target);
        }

        $contractVersion = $version === 'v1' ? 'ext_lms-v1' : 'ext_lms-v2';
        $defaultEndpoint = $version === 'v1' ? '/mock/ext-lms/v1/grades' : '/mock/ext-lms/v2/grades';
        $endpointKey = $version === 'v1' ? 'grades_v1' : 'grades_v2';

        $payload = $this->context->fetchJsonPayload(
            $target->endpointUrl($endpointKey, $defaultEndpoint),
            $target->headers,
            $target->query,
            $contractVersion,
        );
        $items = $this->context->extractItemsList($payload, $contractVersion);

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->context->ingestionRepo->beginBatch($uuidLote, $target->fuenteId(), $contractVersion, count($items));
        $this->context->tryArchiveSnapshot($loteId, $uuidLote, 'ext_lms', json_encode($payload, JSON_THROW_ON_ERROR), 'application/json');

        $batchItems = [];
        foreach ($items as $idx => $item) {
            $arr = is_array($item) ? $item : ['invalid_item' => $item];
            $dni = $version === 'v1'
                ? trim((string) ($arr['student_dni'] ?? ''))
                : trim((string) (($arr['learner']['dni'] ?? null) ?: ($arr['student_dni'] ?? '')));
            $course = $version === 'v1'
                ? trim((string) ($arr['course_code'] ?? ''))
                : trim((string) (($arr['course']['code'] ?? null) ?: ($arr['course_code'] ?? '')));
            $term = $version === 'v1'
                ? trim((string) ($arr['term_code'] ?? ''))
                : trim((string) (($arr['course']['term'] ?? null) ?: ($arr['term_code'] ?? '')));

            $batchItems[] = [
                'clave_natural' => $dni !== '' ? sprintf('%s|%s|%s', $dni, $course, $term) : 'lms-item-' . ($idx + 1),
                'raw' => $arr,
            ];
        }

        $summary = $this->context->ingestionRepo->processBatchItems(
            $loteId,
            $contractVersion,
            'calificacion',
            $batchItems,
            function (array $entry) use ($loteId, $target, $contractVersion): string {
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $adapted = $this->jsonAdapter->adapt($raw, $contractVersion);
                $dto = CanonicalDtoHydrator::toCalificacionDto($adapted->canonicalData);
                $res = $this->context->ingestionRepo->upsertCalificacion(
                    $loteId,
                    $target->fuenteId(),
                    'ext_lms',
                    $dto,
                    $raw,
                    $adapted->warnings,
                );

                return $res['status'];
            },
        );

        return $this->context->finalizeBatchResult('ext_lms', $uuidLote, $loteId, $summary);
    }

    /**
     * @return array<string, mixed>
     */
    private function syncXml(SourceSyncTarget $target): array
    {
        $response = $this->context->httpClient->fetch(
            $target->endpointUrl('actas_xml', '/mock/ext-lms/v2/actas.xml'),
            $target->headers,
            $target->query,
        );
        if ($response->statusCode >= 400) {
            throw AdaptationException::invalidStructure(
                'ext_lms-v2-xml',
                'external_http_error',
                sprintf('La fuente externa ext_lms XML respondió con HTTP %d.', $response->statusCode),
            );
        }

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->context->ingestionRepo->beginBatch($uuidLote, $target->fuenteId(), 'ext_lms-v2-xml', 1);
        $this->context->tryArchiveSnapshot($loteId, $uuidLote, 'ext_lms', $response->body, 'application/xml');

        try {
            $adapted = $this->xmlAdapter->adapt($response->body);
        } catch (Throwable $exception) {
            $this->context->logger->error('Fallo de adaptación XML en sincronización ext_lms', [
                'lote_uuid' => $uuidLote,
                'error' => $exception->getMessage(),
            ]);
            $erroresPayload = ($exception instanceof AdaptationException || $exception instanceof XmlSecurityException)
                ? ['message' => $exception->getMessage(), 'details' => $exception->getDetails()]
                : PdoBatchEventStore::sanitizeUnexpectedErrorDetails(
                    $exception,
                    'invalid_xml',
                    'Error interno al adaptar el acta XML externa.',
                );
            $this->context->ingestionRepo->recordEvent(
                $loteId,
                'acta_xml',
                'externalAcademicReport',
                'ext_lms-v2-xml',
                'error_adaptacion',
                $exception instanceof AdaptationException ? $exception->getReasonCode() : 'invalid_xml',
                ['xml_length' => strlen($response->body)],
                $erroresPayload,
            );
            $this->context->ingestionRepo->finishBatch($loteId, 1, 0, 0, 1, 'fallido');

            if ($exception instanceof AdaptationException) {
                throw new AdaptationException(
                    $exception->getMessage(),
                    $exception->getReasonCode(),
                    array_merge($exception->getDetails(), ['lote_uuid' => $uuidLote, 'estado_lote' => 'fallido']),
                );
            }

            throw $exception;
        }

        $registros = is_array($adapted->canonicalData['registros'] ?? null) ? $adapted->canonicalData['registros'] : [];
        $batchItems = [];
        foreach ($registros as $idx => $reg) {
            if (!is_array($reg)) {
                continue;
            }
            $batchItems[] = [
                'clave_natural' => sprintf(
                    '%s|%s|%s',
                    (string) ($reg['cedula'] ?? 'xml-' . ($idx + 1)),
                    (string) ($reg['asignatura_codigo'] ?? ''),
                    (string) ($reg['periodo_codigo'] ?? ''),
                ),
                'raw' => $reg,
                'warnings' => $adapted->warnings,
            ];
        }

        $summary = $this->context->ingestionRepo->processBatchItems(
            $loteId,
            'ext_lms-v2-xml',
            'calificacion',
            $batchItems,
            function (array $entry) use ($loteId, $target): string {
                $reg = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $dto = CanonicalDtoHydrator::toCalificacionDto($reg);
                $warnings = is_array($entry['warnings'] ?? null) ? $entry['warnings'] : [];
                $res = $this->context->ingestionRepo->upsertCalificacion(
                    $loteId,
                    $target->fuenteId(),
                    'ext_lms',
                    $dto,
                    $reg,
                    $warnings,
                    'Sincronización XML externo ext_lms',
                    'acta_xml',
                );

                return $res['status'];
            },
        );

        return $this->context->finalizeBatchResult('ext_lms', $uuidLote, $loteId, $summary);
    }
}
