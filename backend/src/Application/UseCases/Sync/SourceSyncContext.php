<?php

declare(strict_types=1);

namespace App\Application\UseCases\Sync;

use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Contract\SourceHttpClientInterface;
use App\Domain\Exception\AdaptationException;
use App\Infrastructure\Persistence\PdoAdminRepository;
use App\Infrastructure\Persistence\PdoIngestionRepository;
use App\Infrastructure\Storage\ArchiveStorageFactory;
use App\Infrastructure\Storage\EnvSecretResolver;
use JsonException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Shared HTTP fetch, snapshot archiving, and batch finalization helper for source sync handlers.
 */
final class SourceSyncContext
{
    public function __construct(
        public readonly PdoIngestionRepository $ingestionRepo,
        private readonly PdoAdminRepository $adminRepo,
        public readonly SourceHttpClientInterface $httpClient,
        private readonly ArchiveStorageFactory $storageFactory,
        public readonly LoggerInterface $logger,
        private readonly string $externalApiBaseUrl = 'http://localhost',
        private readonly ?ArchiveStorageInterface $storageOverride = null,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public function resolveBaseUrl(array $config): string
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
    public function resolveAuthHeaders(array $config): array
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
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    public function fetchJsonPayload(string $url, array $headers, array $query, string $sourceVersion): array
    {
        $response = $this->httpClient->fetch($url, $headers, $query);
        if ($response->statusCode >= 400) {
            $this->logger->warning('Fallo HTTP al consultar fuente externa.', [
                'source' => $sourceVersion,
                'status_code' => $response->statusCode,
            ]);
            throw AdaptationException::invalidStructure(
                source: $sourceVersion,
                reasonCode: 'external_http_error',
                message: sprintf('La fuente externa %s respondió HTTP %d.', $sourceVersion, $response->statusCode),
                extraDetails: ['status_code' => $response->statusCode],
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
    public function extractItemsList(array $payload, string $sourceVersion): array
    {
        if (isset($payload['items']) && is_array($payload['items'])) {
            return array_values($payload['items']);
        }

        if (array_is_list($payload)) {
            return $payload;
        }

        throw AdaptationException::missingRequiredFields($sourceVersion, ['items']);
    }

    public function tryArchiveSnapshot(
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
            $this->logger->warning('No se pudo archivar snapshot crudo del lote.', [
                'lote_uuid' => $uuidLote,
                'source' => $sourceCode,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $summary
     * @return array<string, mixed>
     */
    public function finalizeBatchResult(string $sourceCode, string $uuidLote, int $loteId, array $summary): array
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
     * Shared JSON batch sync pipeline: fetch -> beginBatch -> archive snapshot -> process items -> finalize.
     *
     * @param callable(array<string, mixed>, int): string $naturalKeyResolver
     * @param callable(array<string, mixed>, int): string $itemProcessor
     * @return array<string, mixed>
     */
    public function runSimpleJsonBatchSync(
        SourceSyncTarget $target,
        string $sourceCode,
        string $endpointKey,
        string $defaultEndpoint,
        string $contractVersion,
        string $entidadTipo,
        callable $naturalKeyResolver,
        callable $itemProcessor,
    ): array {
        $payload = $this->fetchJsonPayload(
            $target->endpointUrl($endpointKey, $defaultEndpoint),
            $target->headers,
            $target->query,
            $contractVersion,
        );
        $items = $this->extractItemsList($payload, $contractVersion);

        $uuidLote = \App\Application\UseCases\CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->ingestionRepo->beginBatch($uuidLote, $target->fuenteId(), $contractVersion, count($items));
        $this->tryArchiveSnapshot($loteId, $uuidLote, $sourceCode, json_encode($payload, JSON_THROW_ON_ERROR), 'application/json');

        $batchItems = [];
        foreach ($items as $idx => $item) {
            $arr = is_array($item) ? $item : ['invalid_item' => $item];
            $batchItems[] = [
                'clave_natural' => $naturalKeyResolver($arr, $idx),
                'raw' => $arr,
            ];
        }

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            $contractVersion,
            $entidadTipo,
            $batchItems,
            static fn (array $entry): string => $itemProcessor(
                is_array($entry['raw'] ?? null) ? $entry['raw'] : [],
                $loteId,
            ),
        );

        return $this->finalizeBatchResult($sourceCode, $uuidLote, $loteId, $summary);
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeJsonObject(string $raw): array
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (RuntimeException|JsonException) {
            return [];
        }
    }
}
