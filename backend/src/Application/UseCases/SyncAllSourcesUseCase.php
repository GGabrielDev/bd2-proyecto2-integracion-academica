<?php

declare(strict_types=1);

namespace App\Application\UseCases;

use App\Application\DomainRules\SourceOfTruthPolicy;
use App\Domain\Exception\AdaptationException;

/**
 * Orchestrates full topological synchronization across all 4 heterogeneous sources:
 * ext_admision -> ext_bienestar -> ext_registro -> ext_lms.
 */
final class SyncAllSourcesUseCase
{
    public function __construct(
        private readonly SyncSourceUseCase $syncSource,
        private readonly SourceOfTruthPolicy $sourceOfTruthPolicy = new SourceOfTruthPolicy(),
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function execute(array $options = []): array
    {
        $order = [];
        $results = [];
        $hasErrors = false;
        $hasSuccess = false;

        foreach ($this->sourceOfTruthPolicy->syncOrder() as $source) {
            $code = $source->value;
            $order[] = $code;
            $sourceOptions = is_array($options[$code] ?? null) ? $options[$code] : $options;

            try {
                $summary = $this->syncSource->execute($code, $sourceOptions);
                $results[$code] = $summary;
                $hasSuccess = true;
                if (($summary['total_errores'] ?? 0) > 0) {
                    $hasErrors = true;
                }
            } catch (AdaptationException $exception) {
                $hasErrors = true;
                $results[$code] = [
                    'sistema_fuente' => $code,
                    'estado_lote' => 'fallido',
                    'error' => $exception->getMessage(),
                    'details' => $exception->getDetails(),
                ];
            }
        }

        $overallStatus = match (true) {
            !$hasSuccess && $hasErrors => 'fallido',
            $hasErrors => 'parcial_con_errores',
            default => 'completado',
        };

        return [
            'order' => $order,
            'overall_status' => $overallStatus,
            'sources' => $results,
        ];
    }
}
