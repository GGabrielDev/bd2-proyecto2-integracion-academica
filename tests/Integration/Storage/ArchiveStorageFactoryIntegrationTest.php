<?php

declare(strict_types=1);

namespace Tests\Integration\Storage;

use App\Domain\Contract\ArchiveStorageInterface;
use App\Infrastructure\Storage\ArchiveStorageFactory;
use App\Infrastructure\Storage\EnvSecretResolver;
use App\Infrastructure\Storage\LocalMountArchiveStorage;
use App\Infrastructure\Storage\RemoteHttpArchiveStorage;
use App\Infrastructure\Storage\S3CompatibleArchiveStorage;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ArchiveStorageFactoryIntegrationTest extends TestCase
{
    public function testBuildsAllThreeDriversFromSeedLikeProfilesAndEnvReferences(): void
    {
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'uneg_factory_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir, 0750, true);

        try {
            $env = [
                'ARCHIVE_LOCAL_BASE_PATH' => $tempDir,
                'ARCHIVE_S3_ENDPOINT' => 'https://minio.uneg.local:9000',
                'ARCHIVE_S3_BUCKET' => 'acervo-uneg',
                'ARCHIVE_S3_REGION' => 'us-east-1',
                'ARCHIVE_S3_ACCESS_KEY' => 'MINIO_ACCESS_TEST',
                'ARCHIVE_S3_SECRET_KEY' => 'MINIO_SECRET_TEST',
                'ARCHIVE_REMOTE_HTTP_BASE_URL' => 'https://remote-archive.uneg.local',
                'ARCHIVE_REMOTE_HTTP_TOKEN' => 'REMOTE_TOKEN_TEST',
            ];

            $factory = new ArchiveStorageFactory(new EnvSecretResolver($env));

            $local = $factory->createFromProfile([
                'driver' => 'local_mount',
                'base_uri' => 'local://acervo-archivos',
                'config_json' => '{"base_path_env":"ARCHIVE_LOCAL_BASE_PATH"}',
            ]);
            self::assertInstanceOf(LocalMountArchiveStorage::class, $local);
            self::assertTrue($local->healthCheck());

            $payload = '{"ok":true,"driver":"factory"}';
            $stored = $local->put('snapshots/factory-check.json', $payload, 'application/json');
            self::assertSame($payload, $local->get($stored->storageKey));
            $local->delete($stored->storageKey);

            $s3Mock = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200)])), 'http_errors' => false]);
            $s3 = $factory->createFromProfile([
                'driver' => 's3_compatible',
                'base_uri' => 's3://env-bucket',
                'config_json' => json_encode([
                    'endpoint_env' => 'ARCHIVE_S3_ENDPOINT',
                    'bucket_env' => 'ARCHIVE_S3_BUCKET',
                    'region_env' => 'ARCHIVE_S3_REGION',
                    'access_key_env' => 'ARCHIVE_S3_ACCESS_KEY',
                    'secret_env' => 'ARCHIVE_S3_SECRET_KEY',
                ], JSON_THROW_ON_ERROR),
            ], $s3Mock);
            self::assertInstanceOf(S3CompatibleArchiveStorage::class, $s3);
            self::assertTrue($s3->healthCheck());

            $remoteMock = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200)])), 'http_errors' => false]);
            $remote = $factory->createFromProfile([
                'driver' => 'remote_http',
                'base_uri' => 'https://env-remote-archive',
                'config_json' => '{"base_url_env":"ARCHIVE_REMOTE_HTTP_BASE_URL","token_env":"ARCHIVE_REMOTE_HTTP_TOKEN"}',
            ], $remoteMock);
            self::assertInstanceOf(RemoteHttpArchiveStorage::class, $remote);
            self::assertInstanceOf(ArchiveStorageInterface::class, $remote);
            self::assertTrue($remote->healthCheck());
        } finally {
            $metaFile = $tempDir . DIRECTORY_SEPARATOR . '.archive-meta';
            if (is_dir($metaFile . DIRECTORY_SEPARATOR . 'snapshots')) {
                @rmdir($metaFile . DIRECTORY_SEPARATOR . 'snapshots');
            }
            if (is_dir($metaFile)) {
                @rmdir($metaFile);
            }
            if (is_dir($tempDir . DIRECTORY_SEPARATOR . 'snapshots')) {
                @rmdir($tempDir . DIRECTORY_SEPARATOR . 'snapshots');
            }
            if (is_dir($tempDir)) {
                @rmdir($tempDir);
            }
        }
    }

    public function testCreateDefaultResolvesActiveDriverFromEnvironment(): void
    {
        $factory = new ArchiveStorageFactory(new EnvSecretResolver([
            'ARCHIVE_DEFAULT_DRIVER' => 'remote_http',
            'ARCHIVE_REMOTE_HTTP_BASE_URL' => 'https://remote-archive.uneg.local',
            'ARCHIVE_REMOTE_HTTP_TOKEN' => 'REMOTE_TOKEN_DEFAULT',
        ]));

        $mockClient = new Client([
            'handler' => HandlerStack::create(new MockHandler([new Response(200)])),
            'http_errors' => false,
        ]);

        $storage = $factory->createDefault($mockClient);

        self::assertInstanceOf(RemoteHttpArchiveStorage::class, $storage);
        self::assertTrue($storage->healthCheck());
    }
}
