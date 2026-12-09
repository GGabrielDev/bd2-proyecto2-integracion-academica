<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Exception\StorageException;
use GuzzleHttp\ClientInterface;

/**
 * Factory creating decoupled ArchiveStorageInterface drivers from database profiles and .env references.
 */
final class ArchiveStorageFactory
{
    public function __construct(
        private readonly EnvSecretResolver $secretResolver = new EnvSecretResolver(),
        private readonly ArchiveContentGuard $guard = new ArchiveContentGuard(),
    ) {
    }

    /**
     * Instantiates the default driver configured in ARCHIVE_DEFAULT_DRIVER (local_mount by default).
     *
     * @throws StorageException
     */
    public function createDefault(?ClientInterface $httpClient = null): ArchiveStorageInterface
    {
        $driver = strtolower(trim((string) $this->secretResolver->resolve(
            envVarName: 'ARCHIVE_DEFAULT_DRIVER',
            driver: 'factory',
            required: false,
            default: LocalMountArchiveStorage::DRIVER,
        )));

        $profile = match ($driver) {
            LocalMountArchiveStorage::DRIVER => [
                'driver' => LocalMountArchiveStorage::DRIVER,
                'base_uri' => 'local://acervo-archivos',
                'config_json' => ['base_path_env' => 'ARCHIVE_LOCAL_BASE_PATH'],
            ],
            S3CompatibleArchiveStorage::DRIVER => [
                'driver' => S3CompatibleArchiveStorage::DRIVER,
                'base_uri' => 's3://env-bucket',
                'config_json' => [
                    'endpoint_env' => 'ARCHIVE_S3_ENDPOINT',
                    'bucket_env' => 'ARCHIVE_S3_BUCKET',
                    'region_env' => 'ARCHIVE_S3_REGION',
                    'access_key_env' => 'ARCHIVE_S3_ACCESS_KEY',
                    'secret_env' => 'ARCHIVE_S3_SECRET_KEY',
                ],
            ],
            RemoteHttpArchiveStorage::DRIVER => [
                'driver' => RemoteHttpArchiveStorage::DRIVER,
                'base_uri' => 'https://env-remote-archive',
                'config_json' => [
                    'base_url_env' => 'ARCHIVE_REMOTE_HTTP_BASE_URL',
                    'token_env' => 'ARCHIVE_REMOTE_HTTP_TOKEN',
                ],
            ],
            default => throw StorageException::invalidConfiguration(
                $driver,
                sprintf('Driver de almacenamiento "%s" no soportado.', $driver),
            ),
        };

        return $this->createFromProfile($profile, $httpClient);
    }

    /**
     * Builds a concrete ArchiveStorageInterface from an almacenamientos profile row.
     *
     * @param array<string, mixed> $profile
     * @throws StorageException
     */
    public function createFromProfile(array $profile, ?ClientInterface $httpClient = null): ArchiveStorageInterface
    {
        $driver = strtolower(trim((string) ($profile['driver'] ?? '')));
        if ($driver === '') {
            throw StorageException::invalidConfiguration('unknown', 'Falta el atributo "driver" en el perfil de almacenamiento.');
        }

        if (isset($profile['base_uri']) && is_string($profile['base_uri'])) {
            $this->secretResolver->assertSafeLogicalValue($profile['base_uri'], 'base_uri', $driver);
        }

        $config = $this->parseAndValidateConfig($profile['config_json'] ?? [], $driver);

        return match ($driver) {
            LocalMountArchiveStorage::DRIVER => $this->buildLocalMount($config),
            S3CompatibleArchiveStorage::DRIVER => $this->buildS3Compatible($config, $httpClient),
            RemoteHttpArchiveStorage::DRIVER => $this->buildRemoteHttp($config, $httpClient),
            default => throw StorageException::invalidConfiguration(
                $driver,
                sprintf('Driver de almacenamiento "%s" no soportado.', $driver),
            ),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function parseAndValidateConfig(mixed $rawConfig, string $driver): array
    {
        if (is_string($rawConfig)) {
            return $this->secretResolver->decodeAndValidateConfig($rawConfig, $driver);
        }

        if (is_array($rawConfig)) {
            $this->secretResolver->validateConfig($rawConfig, $driver);

            return $rawConfig;
        }

        throw StorageException::invalidConfiguration($driver, 'config_json debe ser un objeto JSON o arreglo asociativo.');
    }

    /**
     * @param array<string, mixed> $config
     */
    private function buildLocalMount(array $config): LocalMountArchiveStorage
    {
        $usesDefaultEnv = !isset($config['base_path_env']) || $config['base_path_env'] === 'ARCHIVE_LOCAL_BASE_PATH';

        $basePath = $this->secretResolver->resolveConfigKey(
            config: $config,
            configKey: 'base_path_env',
            driver: LocalMountArchiveStorage::DRIVER,
            required: !$usesDefaultEnv,
            defaultEnvVar: 'ARCHIVE_LOCAL_BASE_PATH',
            defaultValue: $usesDefaultEnv ? LocalMountArchiveStorage::DEFAULT_BASE_PATH : null,
        );

        return new LocalMountArchiveStorage((string) $basePath, $this->guard);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function buildS3Compatible(array $config, ?ClientInterface $httpClient): S3CompatibleArchiveStorage
    {
        $endpoint = (string) $this->secretResolver->resolveConfigKey($config, 'endpoint_env', S3CompatibleArchiveStorage::DRIVER);
        $bucket = (string) $this->secretResolver->resolveConfigKey($config, 'bucket_env', S3CompatibleArchiveStorage::DRIVER);
        $region = (string) $this->secretResolver->resolveConfigKey(
            config: $config,
            configKey: 'region_env',
            driver: S3CompatibleArchiveStorage::DRIVER,
            required: false,
            defaultEnvVar: 'ARCHIVE_S3_REGION',
            defaultValue: 'us-east-1',
        );
        $accessKey = (string) $this->secretResolver->resolveConfigKey($config, 'access_key_env', S3CompatibleArchiveStorage::DRIVER);
        $secretKey = (string) $this->secretResolver->resolveConfigKey($config, 'secret_env', S3CompatibleArchiveStorage::DRIVER);

        return new S3CompatibleArchiveStorage(
            endpoint: $endpoint,
            bucket: $bucket,
            region: $region,
            accessKey: $accessKey,
            secretKey: $secretKey,
            httpClient: $httpClient,
            guard: $this->guard,
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function buildRemoteHttp(array $config, ?ClientInterface $httpClient): RemoteHttpArchiveStorage
    {
        $baseUrl = (string) $this->secretResolver->resolveConfigKey($config, 'base_url_env', RemoteHttpArchiveStorage::DRIVER);
        $token = (string) $this->secretResolver->resolveConfigKey($config, 'token_env', RemoteHttpArchiveStorage::DRIVER);

        return new RemoteHttpArchiveStorage(
            baseUrl: $baseUrl,
            bearerToken: $token,
            httpClient: $httpClient,
            guard: $this->guard,
        );
    }
}
