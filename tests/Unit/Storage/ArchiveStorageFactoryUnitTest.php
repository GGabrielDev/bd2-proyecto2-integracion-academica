<?php

declare(strict_types=1);

namespace Tests\Unit\Storage;

use App\Domain\Exception\StorageException;
use App\Infrastructure\Storage\ArchiveStorageFactory;
use App\Infrastructure\Storage\EnvSecretResolver;
use App\Infrastructure\Storage\LocalMountArchiveStorage;
use PHPUnit\Framework\TestCase;

final class ArchiveStorageFactoryUnitTest extends TestCase
{
    public function testCreatesDefaultLocalMountDriverInAcervoPathOutsidePublic(): void
    {
        $factory = new ArchiveStorageFactory(new EnvSecretResolver([]));

        $storage = $factory->createDefault();

        self::assertInstanceOf(LocalMountArchiveStorage::class, $storage);
        self::assertSame('/mnt/acervo-archivos', $storage->getBasePath());
    }

    public function testRejectsUnsupportedDriverAndRigidBaseUri(): void
    {
        $factory = new ArchiveStorageFactory(new EnvSecretResolver([]));

        try {
            $factory->createFromProfile([
                'driver' => 'ftp_legacy',
                'base_uri' => 'ftp://acervo',
                'config_json' => '{}',
            ]);
            self::fail('Se esperaba StorageException para driver no soportado.');
        } catch (StorageException $exception) {
            self::assertSame('invalid_storage_config', $exception->getReasonCode());
        }

        $this->expectException(StorageException::class);
        $factory->createFromProfile([
            'driver' => 'local_mount',
            'base_uri' => '/mnt/acervo-archivos',
            'config_json' => '{"base_path_env":"ARCHIVE_LOCAL_BASE_PATH"}',
        ]);
    }

    public function testRejectsPlaintextSecretsPassedThroughProfileConfigJson(): void
    {
        $factory = new ArchiveStorageFactory(new EnvSecretResolver([]));

        try {
            $factory->createFromProfile([
                'driver' => 'remote_http',
                'base_uri' => 'https://env-remote-archive',
                'config_json' => '{"base_url_env":"ARCHIVE_REMOTE_HTTP_BASE_URL","token":"RAW_SECRET_LEAK"}',
            ]);
            self::fail('Se esperaba StorageException por token en texto plano.');
        } catch (StorageException $exception) {
            self::assertSame('invalid_storage_config', $exception->getReasonCode());
            self::assertStringNotContainsString('RAW_SECRET_LEAK', $exception->getMessage());
        }
    }
}
