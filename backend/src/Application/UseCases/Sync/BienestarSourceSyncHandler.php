<?php

declare(strict_types=1);

namespace App\Application\UseCases\Sync;

use App\Application\Adapters\ExtBienestarAdapter;
use App\Application\UseCases\CanonicalDtoHydrator;

/**
 * Synchronizes ext_bienestar grants into partial student socioeconomic benefit profiles.
 */
final class BienestarSourceSyncHandler
{
    public function __construct(
        private readonly SourceSyncContext $context,
        private readonly ExtBienestarAdapter $adapter,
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
        $endpoint = (string) ($config['endpoints']['grants'] ?? '/mock/ext-bienestar/v1/grants');
        $payload = $this->context->fetchJsonPayload($baseUrl . $endpoint, $headers, $query, 'ext_bienestar-v1');
        $items = $this->context->extractItemsList($payload, 'ext_bienestar-v1');

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->context->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], 'ext_bienestar-v1', count($items));
        $this->context->tryArchiveSnapshot($loteId, $uuidLote, 'ext_bienestar', json_encode($payload, JSON_THROW_ON_ERROR), 'application/json');

        $batchItems = [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                $item = ['invalid_item' => $item];
            }
            $dni = trim((string) ($item['citizen_id'] ?? ''));
            $batchItems[] = [
                'clave_natural' => $dni !== '' ? $dni : 'bienestar-item-' . ($idx + 1),
                'raw' => $item,
            ];
        }

        $summary = $this->context->ingestionRepo->processBatchItems(
            $loteId,
            'ext_bienestar-v1',
            'beneficio_socioeconomico',
            $batchItems,
            function (array $entry) use ($loteId): string {
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $adapted = $this->adapter->adapt($raw);
                $dto = CanonicalDtoHydrator::toBeneficioDto($adapted->canonicalData);
                $res = $this->context->ingestionRepo->enrichBeneficioSocioeconomico(
                    $loteId,
                    'ext_bienestar',
                    $dto,
                    $raw,
                    $adapted->warnings,
                );

                return $res['status'];
            },
        );

        return $this->context->finalizeBatchResult('ext_bienestar', $uuidLote, $loteId, $summary);
    }
}
