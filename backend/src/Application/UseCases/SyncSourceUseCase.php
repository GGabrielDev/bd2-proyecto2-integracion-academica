<?php

declare(strict_types=1);

namespace App\Application\UseCases;

use App\Application\Adapters\ExtAdmisionAdapter;
use App\Application\Adapters\ExtBienestarAdapter;
use App\Application\Adapters\ExtLmsJsonAdapter;
use App\Application\Adapters\ExtLmsXmlAdapter;
use App\Application\Adapters\ExtRegistroAdapter;
use App\Application\UseCases\Sync\AdmisionSourceSyncHandler;
use App\Application\UseCases\Sync\BienestarSourceSyncHandler;
use App\Application\UseCases\Sync\LmsSourceSyncHandler;
use App\Application\UseCases\Sync\RegistroSourceSyncHandler;
use App\Application\UseCases\Sync\SourceSyncContext;
use App\Application\UseCases\Sync\SourceSyncTarget;
use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Contract\SourceHttpClientInterface;
use App\Domain\Exception\AdaptationException;
use App\Domain\Model\FuenteExterna;
use App\Infrastructure\Persistence\PdoAdminRepository;
use App\Infrastructure\Persistence\PdoIngestionRepository;
use App\Infrastructure\Storage\ArchiveStorageFactory;
use Psr\Log\LoggerInterface;

/**
 * Coordinates synchronization of a single external source by dispatching to the
 * source-specific sync handler.
 */
final class SyncSourceUseCase
{
    private readonly SourceSyncContext $context;
    private readonly AdmisionSourceSyncHandler $admisionHandler;
    private readonly BienestarSourceSyncHandler $bienestarHandler;
    private readonly RegistroSourceSyncHandler $registroHandler;
    private readonly LmsSourceSyncHandler $lmsHandler;

    public function __construct(
        private readonly PdoIngestionRepository $ingestionRepo,
        PdoAdminRepository $adminRepo,
        SourceHttpClientInterface $httpClient,
        ExtAdmisionAdapter $admisionAdapter,
        ExtBienestarAdapter $bienestarAdapter,
        ExtRegistroAdapter $registroAdapter,
        ExtLmsJsonAdapter $lmsJsonAdapter,
        ExtLmsXmlAdapter $lmsXmlAdapter,
        ArchiveStorageFactory $storageFactory,
        LoggerInterface $logger,
        string $externalApiBaseUrl = 'http://localhost',
        ?ArchiveStorageInterface $storageOverride = null,
    ) {
        $this->context = new SourceSyncContext(
            $ingestionRepo,
            $adminRepo,
            $httpClient,
            $storageFactory,
            $logger,
            $externalApiBaseUrl,
            $storageOverride,
        );
        $this->admisionHandler = new AdmisionSourceSyncHandler($this->context, $admisionAdapter);
        $this->bienestarHandler = new BienestarSourceSyncHandler($this->context, $bienestarAdapter);
        $this->registroHandler = new RegistroSourceSyncHandler($this->context, $registroAdapter);
        $this->lmsHandler = new LmsSourceSyncHandler($this->context, $lmsJsonAdapter, $lmsXmlAdapter);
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

        $config = $this->context->decodeJsonObject((string) ($fuente['config_json'] ?? '{}'));
        $target = new SourceSyncTarget(
            fuente: $fuente,
            config: $config,
            baseUrl: $this->context->resolveBaseUrl($config),
            headers: $this->context->resolveAuthHeaders($config),
            query: $this->buildQueryFlags($options),
        );

        return match ($fuenteEnum) {
            FuenteExterna::EXT_ADMISION => $this->admisionHandler->sync($target),
            FuenteExterna::EXT_BIENESTAR => $this->bienestarHandler->sync($target),
            FuenteExterna::EXT_REGISTRO => $this->registroHandler->sync($target),
            FuenteExterna::EXT_LMS => $this->lmsHandler->sync($target, $options),
        };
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
}
