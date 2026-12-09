<?php

declare(strict_types=1);

namespace App\Application\UseCases;

use App\Application\Adapters\ExtAdmisionAdapter;
use App\Application\Adapters\ExtBienestarAdapter;
use App\Application\Adapters\ExtLmsJsonAdapter;
use App\Application\Adapters\ExtLmsXmlAdapter;
use App\Application\Adapters\ExtRegistroAdapter;
use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Contract\SourceHttpClientInterface;
use App\Domain\Exception\AdaptationException;
use App\Domain\Model\FuenteExterna;
use App\Infrastructure\Persistence\PdoAdminRepository;
use App\Infrastructure\Persistence\PdoIngestionRepository;
use App\Infrastructure\Storage\ArchiveStorageFactory;
use App\Infrastructure\Storage\EnvSecretResolver;
use JsonException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Synchronizes a single external source (ext_admision, ext_bienestar, ext_registro, ext_lms)
 * via real HTTP calls, adapting payloads into the canonical UNEG model before PDO persistence.
 */
final class SyncSourceUseCase
{
    public function __construct(
        private readonly PdoIngestionRepository $ingestionRepo,
        private readonly PdoAdminRepository $adminRepo,
        private readonly SourceHttpClientInterface $httpClient,
        private readonly ExtAdmisionAdapter $admisionAdapter,
        private readonly ExtBienestarAdapter $bienestarAdapter,
        private readonly ExtRegistroAdapter $registroAdapter,
        private readonly ExtLmsJsonAdapter $lmsJsonAdapter,
        private readonly ExtLmsXmlAdapter $lmsXmlAdapter,
        private readonly ArchiveStorageFactory $storageFactory,
        private readonly LoggerInterface $logger,
        private readonly string $externalApiBaseUrl = 'http://localhost',
        private readonly ?ArchiveStorageInterface $storageOverride = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function execute(string $sourceCode, array $options = []): array
    {
        $fuenteEnum = FuenteExterna::tryFrom($sourceCode);
        if ($fuenteEnum === null) {
            throw AdaptationException::invalidStructure(
                source: $sourceCode,
                reasonCode: 'unknown_source',
                message: sprintf('Sistema fuente "%s" no reconocido en el modelo UNEG.', $sourceCode),
            );
        }

        $fuente = $this->ingestionRepo->findFuenteByCodigo($sourceCode);
        if ($fuente === null || ((int) ($fuente['activo'] ?? 0)) !== 1) {
            throw AdaptationException::invalidStructure(
                source: $sourceCode,
                reasonCode: 'source_unavailable',
                message: sprintf('El sistema fuente "%s" no existe o está inactivo.', $sourceCode),
            );
        }

        $config = $this->decodeJsonObject((string) ($fuente['config_json'] ?? '{}'));
        $baseUrl = $this->resolveBaseUrl($config);
        $headers = $this->resolveAuthHeaders($config);
        $query = $this->buildQueryFlags($options);

        return match ($fuenteEnum) {
            FuenteExterna::EXT_ADMISION => $this->syncAdmision($fuente, $config, $baseUrl, $headers, $query),
            FuenteExterna::EXT_BIENESTAR => $this->syncBienestar($fuente, $config, $baseUrl, $headers, $query),
            FuenteExterna::EXT_REGISTRO => $this->syncRegistro($fuente, $config, $baseUrl, $headers, $query),
            FuenteExterna::EXT_LMS => $this->syncLms($fuente, $config, $baseUrl, $headers, $query, $options),
        };
    }

    /**
     * @param array<string, mixed> $fuente
     * @param array<string, mixed> $config
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function syncAdmision(array $fuente, array $config, string $baseUrl, array $headers, array $query): array
    {
        $endpoint = (string) ($config['endpoints']['applicants'] ?? '/mock/ext-admision/v1/applicants');
        $payload = $this->fetchJsonPayload($baseUrl . $endpoint, $headers, $query, 'ext_admision-v1');
        $items = $this->extractItemsList($payload, 'ext_admision-v1');

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], 'ext_admision-v1', count($items));
        $this->tryArchiveSnapshot($loteId, $uuidLote, 'ext_admision', json_encode($payload, JSON_THROW_ON_ERROR), 'application/json');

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

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            'ext_admision-v1',
            'estudiante',
            $batchItems,
            function (array $entry) use ($loteId, $fuente): string {
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $adapted = $this->admisionAdapter->adapt($raw);
                $dto = CanonicalDtoHydrator::toEstudianteDto($adapted->canonicalData);
                $res = $this->ingestionRepo->upsertEstudiante(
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

        return $this->finalizeBatchResult('ext_admision', $uuidLote, $loteId, $summary);
    }

    /**
     * @param array<string, mixed> $fuente
     * @param array<string, mixed> $config
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function syncBienestar(array $fuente, array $config, string $baseUrl, array $headers, array $query): array
    {
        $endpoint = (string) ($config['endpoints']['grants'] ?? '/mock/ext-bienestar/v1/grants');
        $payload = $this->fetchJsonPayload($baseUrl . $endpoint, $headers, $query, 'ext_bienestar-v1');
        $items = $this->extractItemsList($payload, 'ext_bienestar-v1');

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], 'ext_bienestar-v1', count($items));
        $this->tryArchiveSnapshot($loteId, $uuidLote, 'ext_bienestar', json_encode($payload, JSON_THROW_ON_ERROR), 'application/json');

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

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            'ext_bienestar-v1',
            'beneficio_socioeconomico',
            $batchItems,
            function (array $entry) use ($loteId): string {
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $adapted = $this->bienestarAdapter->adapt($raw);
                $dto = CanonicalDtoHydrator::toBeneficioDto($adapted->canonicalData);
                $res = $this->ingestionRepo->enrichBeneficioSocioeconomico(
                    $loteId,
                    'ext_bienestar',
                    $dto,
                    $raw,
                    $adapted->warnings,
                );

                return $res['status'];
            },
        );

        return $this->finalizeBatchResult('ext_bienestar', $uuidLote, $loteId, $summary);
    }

    /**
     * @param array<string, mixed> $fuente
     * @param array<string, mixed> $config
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function syncRegistro(array $fuente, array $config, string $baseUrl, array $headers, array $query): array
    {
        $endpoints = is_array($config['endpoints'] ?? null) ? $config['endpoints'] : [];
        $termsPayload = $this->fetchJsonPayload($baseUrl . (string) ($endpoints['terms'] ?? '/mock/ext-registro/v1/terms'), $headers, $query, 'ext_registro-v1');
        $coursesPayload = $this->fetchJsonPayload($baseUrl . (string) ($endpoints['courses'] ?? '/mock/ext-registro/v1/courses'), $headers, $query, 'ext_registro-v1');
        $enrollmentsPayload = $this->fetchJsonPayload($baseUrl . (string) ($endpoints['enrollments'] ?? '/mock/ext-registro/v1/enrollments'), $headers, $query, 'ext_registro-v1');

        $terms = $this->extractItemsList($termsPayload, 'ext_registro-v1');
        $courses = $this->extractItemsList($coursesPayload, 'ext_registro-v1');
        $enrollments = $this->extractItemsList($enrollmentsPayload, 'ext_registro-v1');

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

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], 'ext_registro-v1', count($batchItems));
        $snapshotPayload = json_encode([
            'terms' => $termsPayload,
            'courses' => $coursesPayload,
            'enrollments' => $enrollmentsPayload,
        ], JSON_THROW_ON_ERROR);
        $this->tryArchiveSnapshot($loteId, $uuidLote, 'ext_registro', $snapshotPayload, 'application/json');

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            'ext_registro-v1',
            'inscripcion',
            $batchItems,
            function (array $entry) use ($loteId, $fuente): string {
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $kind = (string) ($entry['kind'] ?? 'inscripcion');

                if ($kind === 'periodo') {
                    $dto = CanonicalDtoHydrator::toPeriodoDto($raw);
                    $res = $this->ingestionRepo->upsertPeriodoAcademico($loteId, 'ext_registro', $dto, $raw);

                    return $res['status'];
                }

                if ($kind === 'asignatura') {
                    $dto = CanonicalDtoHydrator::toAsignaturaDto($raw);
                    $res = $this->ingestionRepo->upsertAsignatura($loteId, 'ext_registro', $dto, $raw);

                    return $res['status'];
                }

                $overrideAttempt = is_array($raw['student_override_attempt'] ?? null) ? $raw['student_override_attempt'] : null;
                $cleanPayload = $raw;
                unset($cleanPayload['student_override_attempt']);

                $adapted = $this->registroAdapter->adapt($cleanPayload);
                $dto = CanonicalDtoHydrator::toInscripcionDto($adapted->canonicalData);
                $res = $this->ingestionRepo->upsertInscripcion(
                    $loteId,
                    (int) $fuente['id'],
                    'ext_registro',
                    $dto,
                    $raw,
                    $adapted->warnings,
                    $overrideAttempt,
                );

                return $res['status'];
            },
        );

        return $this->finalizeBatchResult('ext_registro', $uuidLote, $loteId, $summary);
    }

    /**
     * @param array<string, mixed> $fuente
     * @param array<string, mixed> $config
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function syncLms(array $fuente, array $config, string $baseUrl, array $headers, array $query, array $options): array
    {
        $format = strtolower(trim((string) ($options['format'] ?? 'json')));
        $version = strtolower(trim((string) ($options['version'] ?? ($fuente['version_activa'] ?? 'v2'))));
        $endpoints = is_array($config['endpoints'] ?? null) ? $config['endpoints'] : [];

        if ($format === 'xml' || $version === 'xml') {
            return $this->syncLmsXml($fuente, $endpoints, $baseUrl, $headers, $query);
        }

        $contractVersion = $version === 'v1' ? 'ext_lms-v1' : 'ext_lms-v2';
        $defaultEndpoint = $version === 'v1' ? '/mock/ext-lms/v1/grades' : '/mock/ext-lms/v2/grades';
        $endpointKey = $version === 'v1' ? 'grades_v1' : 'grades_v2';
        $endpoint = (string) ($endpoints[$endpointKey] ?? $defaultEndpoint);

        $payload = $this->fetchJsonPayload($baseUrl . $endpoint, $headers, $query, $contractVersion);
        $items = $this->extractItemsList($payload, $contractVersion);

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], $contractVersion, count($items));
        $this->tryArchiveSnapshot($loteId, $uuidLote, 'ext_lms', json_encode($payload, JSON_THROW_ON_ERROR), 'application/json');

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

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            $contractVersion,
            'calificacion',
            $batchItems,
            function (array $entry) use ($loteId, $fuente, $contractVersion): string {
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $adapted = $this->lmsJsonAdapter->adapt($raw, $contractVersion);
                $dto = CanonicalDtoHydrator::toCalificacionDto($adapted->canonicalData);
                $res = $this->ingestionRepo->upsertCalificacion(
                    $loteId,
                    (int) $fuente['id'],
                    'ext_lms',
                    $dto,
                    $raw,
                    $adapted->warnings,
                );

                return $res['status'];
            },
        );

        return $this->finalizeBatchResult('ext_lms', $uuidLote, $loteId, $summary);
    }

    /**
     * @param array<string, mixed> $fuente
     * @param array<string, mixed> $endpoints
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function syncLmsXml(array $fuente, array $endpoints, string $baseUrl, array $headers, array $query): array
    {
        $endpoint = (string) ($endpoints['actas_xml'] ?? '/mock/ext-lms/v2/actas.xml');
        $response = $this->httpClient->fetch($baseUrl . $endpoint, $headers, $query);
        if ($response->statusCode >= 400) {
            throw AdaptationException::invalidStructure(
                'ext_lms-v2-xml',
                'external_http_error',
                sprintf('La fuente externa ext_lms XML respondió con HTTP %d.', $response->statusCode),
            );
        }

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], 'ext_lms-v2-xml', 1);
        $this->tryArchiveSnapshot($loteId, $uuidLote, 'ext_lms', $response->body, 'application/xml');

        try {
            $adapted = $this->lmsXmlAdapter->adapt($response->body);
        } catch (Throwable $exception) {
            $this->logger->error('Fallo de adaptación XML en sincronización ext_lms', [
                'lote_uuid' => $uuidLote,
                'error' => $exception->getMessage(),
            ]);
            $this->ingestionRepo->recordEvent(
                $loteId,
                'acta_xml',
                'externalAcademicReport',
                'ext_lms-v2-xml',
                'error_adaptacion',
                $exception instanceof AdaptationException ? $exception->getReasonCode() : 'invalid_xml',
                ['xml_length' => strlen($response->body)],
                ['message' => $exception->getMessage()],
            );
            $this->ingestionRepo->finishBatch($loteId, 1, 0, 0, 1, 'fallido');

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

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            'ext_lms-v2-xml',
            'calificacion',
            $batchItems,
            function (array $entry) use ($loteId, $fuente): string {
                $reg = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];
                $dto = CanonicalDtoHydrator::toCalificacionDto($reg);
                $warnings = is_array($entry['warnings'] ?? null) ? $entry['warnings'] : [];
                $res = $this->ingestionRepo->upsertCalificacion(
                    $loteId,
                    (int) $fuente['id'],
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

        return $this->finalizeBatchResult('ext_lms', $uuidLote, $loteId, $summary);
    }

    /**
     * @param array<string, mixed> $summary
     * @return array<string, mixed>
     */
    private function finalizeBatchResult(string $sourceCode, string $uuidLote, int $loteId, array $summary): array
    {
        if (($summary['estado_lote'] ?? '') === 'fallido') {
            $this->logger->error(sprintf('Sincronización de %s fallida totalmente en lote %s.', $sourceCode, $uuidLote), $summary);
            throw AdaptationException::invalidStructure(
                source: $sourceCode,
                reasonCode: 'batch_total_adaptation_failure',
                message: sprintf('Error de adaptación en %s: ningún registro del lote pudo integrarse.', $sourceCode),
                extraDetails: [
                    'lote_id' => $loteId,
                    'lote_uuid' => $uuidLote,
                    'estado_lote' => $summary['estado_lote'],
                    'total_recibidos' => $summary['total_recibidos'],
                    'total_errores' => $summary['total_errores'],
                ],
            );
        }

        return array_merge([
            'sistema_fuente' => $sourceCode,
            'lote_id' => $loteId,
            'lote_uuid' => $uuidLote,
        ], $summary);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function fetchJsonPayload(string $url, array $headers, array $query, string $sourceVersion): array
    {
        $response = $this->httpClient->fetch($url, $headers, $query);
        if ($response->statusCode >= 400) {
            throw AdaptationException::invalidStructure(
                source: $sourceVersion,
                reasonCode: 'external_http_error',
                message: sprintf('La fuente externa %s respondió HTTP %d.', $sourceVersion, $response->statusCode),
                extraDetails: ['status_code' => $response->statusCode, 'url' => $url],
            );
        }

        try {
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw AdaptationException::invalidStructure(
                source: $sourceVersion,
                reasonCode: 'invalid_external_json',
                message: sprintf('La fuente externa %s devolvió un JSON inválido.', $sourceVersion),
            );
        }

        if (!is_array($decoded)) {
            throw AdaptationException::invalidStructure(
                source: $sourceVersion,
                reasonCode: 'invalid_external_json',
                message: sprintf('La fuente externa %s devolvió una estructura no objetual.', $sourceVersion),
            );
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<mixed>
     */
    private function extractItemsList(array $payload, string $sourceVersion): array
    {
        if (isset($payload['items']) && is_array($payload['items'])) {
            return array_values($payload['items']);
        }

        if (array_is_list($payload)) {
            return $payload;
        }

        throw AdaptationException::missingRequiredFields($sourceVersion, ['items']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function resolveBaseUrl(array $config): string
    {
        $envKey = $config['base_url_env'] ?? null;
        if (is_string($envKey) && $envKey !== '') {
            $resolved = (new EnvSecretResolver())->resolve($envKey, 'http_source', required: false, default: $this->externalApiBaseUrl);
            if ($resolved !== null && trim($resolved) !== '') {
                return rtrim(trim($resolved), '/');
            }
        }

        return rtrim($this->externalApiBaseUrl, '/');
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, string>
     */
    private function resolveAuthHeaders(array $config): array
    {
        $tokenEnv = $config['token_env'] ?? null;
        if (!is_string($tokenEnv) || $tokenEnv === '') {
            return [];
        }

        $token = (new EnvSecretResolver())->resolve($tokenEnv, 'http_source', required: false);
        if ($token === null || trim($token) === '') {
            return [];
        }

        return ['Authorization' => 'Bearer ' . trim($token)];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, scalar>
     */
    private function buildQueryFlags(array $options): array
    {
        $query = [];
        if (isset($options['simular_cambio_atributo'])) {
            $query['simular_cambio_atributo'] = filter_var($options['simular_cambio_atributo'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        }
        if (isset($options['incluir_rotos'])) {
            $query['incluir_rotos'] = filter_var($options['incluir_rotos'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        }

        return $query;
    }

    private function tryArchiveSnapshot(
        int $loteId,
        string $uuidLote,
        string $sourceCode,
        string $rawContents,
        string $mimeType,
    ): void {
        try {
            $storage = $this->storageOverride;
            $almacenamientoId = null;
            $defaultProfile = $this->adminRepo->findDefaultAlmacenamiento();

            if ($defaultProfile !== null) {
                $almacenamientoId = (int) $defaultProfile['id'];
                if ($storage === null) {
                    $storage = $this->storageFactory->createFromProfile($defaultProfile);
                }
            } elseif ($storage === null) {
                return;
            }

            $ext = $mimeType === 'application/xml' ? 'xml' : 'json';
            $key = sprintf('snapshots/%s/%s.%s', $sourceCode, $uuidLote, $ext);
            $stored = $storage->put($key, $rawContents, $mimeType);

            if ($almacenamientoId !== null) {
                $this->ingestionRepo->attachBatchSnapshot($loteId, $almacenamientoId, $stored->storageKey, $stored->checksumSha256);
            }
        } catch (Throwable $exception) {
            // Snapshot storage unavailability must not prevent tracing ingestion events, but is logged explicitly.
            $this->logger->warning('No se pudo archivar snapshot crudo del lote.', [
                'lote_uuid' => $uuidLote,
                'source' => $sourceCode,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $raw): array
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (RuntimeException|JsonException) {
            return [];
        }
    }
}
