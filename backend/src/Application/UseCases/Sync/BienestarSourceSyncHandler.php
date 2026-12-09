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
     * @return array<string, mixed>
     */
    public function sync(SourceSyncTarget $target): array
    {
        return $this->context->runSimpleJsonBatchSync(
            target: $target,
            sourceCode: 'ext_bienestar',
            endpointKey: 'grants',
            defaultEndpoint: '/mock/ext-bienestar/v1/grants',
            contractVersion: 'ext_bienestar-v1',
            entidadTipo: 'beneficio_socioeconomico',
            naturalKeyResolver: static function (array $item, int $idx): string {
                $dni = trim((string) ($item['citizen_id'] ?? ''));

                return $dni !== '' ? $dni : 'bienestar-item-' . ($idx + 1);
            },
            itemProcessor: function (array $raw, int $loteId): string {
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
    }
}
