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
     * @return array<string, mixed>
     */
    public function sync(SourceSyncTarget $target): array
    {
        return $this->context->runSimpleJsonBatchSync(
            target: $target,
            sourceCode: 'ext_admision',
            endpointKey: 'applicants',
            defaultEndpoint: '/mock/ext-admision/v1/applicants',
            contractVersion: 'ext_admision-v1',
            entidadTipo: 'estudiante',
            naturalKeyResolver: static function (array $item, int $idx): string {
                $dni = trim((string) ($item['student_dni'] ?? ''));

                return $dni !== '' ? $dni : 'admision-item-' . ($idx + 1);
            },
            itemProcessor: function (array $raw, int $loteId) use ($target): string {
                $adapted = $this->adapter->adapt($raw);
                $dto = CanonicalDtoHydrator::toEstudianteDto($adapted->canonicalData);
                $res = $this->context->ingestionRepo->upsertEstudiante(
                    $loteId,
                    $target->fuenteId(),
                    'ext_admision',
                    $dto,
                    $raw,
                    $adapted->warnings,
                );

                return $res['status'];
            },
        );
    }
}
