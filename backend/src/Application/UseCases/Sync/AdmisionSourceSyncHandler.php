<?php

declare(strict_types=1);

namespace App\Application\UseCases\Sync;

use App\Application\Adapters\ExtAdmisionAdapter;
use App\Application\UseCases\CanonicalDtoHydrator;

/**
 * Synchronizes ext_admision applicant payloads into canonical UNEG student records.
 */
final class AdmisionSourceSyncHandler
{
    public function __construct(
        private readonly SourceSyncContext $context,
        private readonly ExtAdmisionAdapter $adapter,
    ) {
    }

    /**
     * @param array<string, mixed> $fuente
     * @param array<string, mixed> $config
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    public function sync(array $fuente, array $config, string $baseUrl, array $headers, array $query): array
    {
        $endpoint = (string) ($config['endpoints']['applicants'] ?? '/mock/ext-admision/v1/applicants');
        $payload = $this->context->fetchJsonPayload($baseUrl . $endpoint, $headers, $query, 'ext_admision-v1');
        $items = $this->context->extractItemsList($payload, 'ext_admision-v1');

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->context->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], 'ext_admision-v1', count($items));
        $this->context->tryArchiveSnapshot($loteId, $uuidLote, 'ext_admision', json_encode($payload, JSON_THROW_ON_ERROR), 'application/json');

        $batchItems = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                $item = ['invalid_item' => $item];
            }
            $dni = trim((string) ($item['student_dni'] ?? ''));
            $batchItems[] = [
                'clave_natural' => $dni !== '' ? $dni : 'admision-item-' . ($idx + 1),
                'raw' => $item,
            ];
        }

        $summary = $this->context->ingestionRepo->processBatchItems(
            $loteId,
            'ext_admision-v1',
            'estudiante',
            $batchItems,
            function (array $entry) use ($loteId, $fuente): string {
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $adapted = $this->adapter->adapt($raw);
                $dto = CanonicalDtoHydrator::toEstudianteDto($adapted->canonicalData);
                $res = $this->context->ingestionRepo->upsertEstudiante(
                    $loteId,
                    (int) $fuente['id'],
                    'ext_admision',
                    $dto,
                    $raw,
                    $adapted->warnings,
                );

                return $res['status'];
            },
        );

        return $this->context->finalizeBatchResult('ext_admision', $uuidLote, $loteId, $summary);
    }
}
