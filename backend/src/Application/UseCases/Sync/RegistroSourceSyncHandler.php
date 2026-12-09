<?php

declare(strict_types=1);

namespace App\Application\UseCases\Sync;

use App\Application\Adapters\ExtRegistroAdapter;
use App\Application\UseCases\CanonicalDtoHydrator;

/**
 * Synchronizes ext_registro academic terms, courses, and student enrollments.
 */
final class RegistroSourceSyncHandler
{
    public function __construct(
        private readonly SourceSyncContext $context,
        private readonly ExtRegistroAdapter $adapter,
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
        $endpoints = is_array($config['endpoints'] ?? null) ? $config['endpoints'] : [];
        $termsPayload = $this->context->fetchJsonPayload($baseUrl . (string) ($endpoints['terms'] ?? '/mock/ext-registro/v1/terms'), $headers, $query, 'ext_registro-v1');
        $coursesPayload = $this->context->fetchJsonPayload($baseUrl . (string) ($endpoints['courses'] ?? '/mock/ext-registro/v1/courses'), $headers, $query, 'ext_registro-v1');
        $enrollmentsPayload = $this->context->fetchJsonPayload($baseUrl . (string) ($endpoints['enrollments'] ?? '/mock/ext-registro/v1/enrollments'), $headers, $query, 'ext_registro-v1');

        $batchItems = $this->buildBatchItems(
            $this->context->extractItemsList($termsPayload, 'ext_registro-v1'),
            $this->context->extractItemsList($coursesPayload, 'ext_registro-v1'),
            $this->context->extractItemsList($enrollmentsPayload, 'ext_registro-v1'),
        );

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->context->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], 'ext_registro-v1', count($batchItems));
        $snapshotPayload = json_encode([
            'terms' => $termsPayload,
            'courses' => $coursesPayload,
            'enrollments' => $enrollmentsPayload,
        ], JSON_THROW_ON_ERROR);
        $this->context->tryArchiveSnapshot($loteId, $uuidLote, 'ext_registro', $snapshotPayload, 'application/json');

        $summary = $this->context->ingestionRepo->processBatchItems(
            $loteId,
            'ext_registro-v1',
            'inscripcion',
            $batchItems,
            function (array $entry) use ($loteId, $fuente): string {
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $kind = (string) ($entry['kind'] ?? 'inscripcion');

                if ($kind === 'periodo') {
                    return $this->context->ingestionRepo->upsertPeriodoAcademico(
                        $loteId,
                        'ext_registro',
                        CanonicalDtoHydrator::toPeriodoDto($raw),
                        $raw,
                    )['status'];
                }

                if ($kind === 'asignatura') {
                    return $this->context->ingestionRepo->upsertAsignatura(
                        $loteId,
                        'ext_registro',
                        CanonicalDtoHydrator::toAsignaturaDto($raw),
                        $raw,
                    )['status'];
                }

                $overrideAttempt = is_array($raw['student_override_attempt'] ?? null) ? $raw['student_override_attempt'] : null;
                $cleanPayload = $raw;
                unset($cleanPayload['student_override_attempt']);

                $adapted = $this->adapter->adapt($cleanPayload);
                $dto = CanonicalDtoHydrator::toInscripcionDto($adapted->canonicalData);

                return $this->context->ingestionRepo->upsertInscripcion(
                    $loteId,
                    (int) $fuente['id'],
                    'ext_registro',
                    $dto,
                    $raw,
                    $adapted->warnings,
                    $overrideAttempt,
                )['status'];
            },
        );

        return $this->context->finalizeBatchResult('ext_registro', $uuidLote, $loteId, $summary);
    }

    /**
     * @param list<mixed> $terms
     * @param list<mixed> $courses
     * @param list<mixed> $enrollments
     * @return list<array<string, mixed>>
     */
    private function buildBatchItems(array $terms, array $courses, array $enrollments): array
    {
        $batchItems = [];
        foreach ($terms as $idx => $item) {
            $arr = is_array($item) ? $item : ['invalid_item' => $item];
            $batchItems[] = [
                'kind' => 'periodo',
                'clave_natural' => trim((string) ($arr['term_code'] ?? 'term-' . ($idx + 1))),
                'raw' => $arr,
            ];
        }
        foreach ($courses as $idx => $item) {
            $arr = is_array($item) ? $item : ['invalid_item' => $item];
            $batchItems[] = [
                'kind' => 'asignatura',
                'clave_natural' => trim((string) ($arr['course_code'] ?? 'course-' . ($idx + 1))),
                'raw' => $arr,
            ];
        }
        foreach ($enrollments as $idx => $item) {
            $arr = is_array($item) ? $item : ['invalid_item' => $item];
            $batchItems[] = [
                'kind' => 'inscripcion',
                'clave_natural' => sprintf(
                    '%s|%s|%s',
                    trim((string) ($arr['student_dni'] ?? 'unknown-' . ($idx + 1))),
                    trim((string) ($arr['course_code'] ?? '')),
                    trim((string) ($arr['term_code'] ?? '')),
                ),
                'raw' => $arr,
            ];
        }

        return $batchItems;
    }
}
