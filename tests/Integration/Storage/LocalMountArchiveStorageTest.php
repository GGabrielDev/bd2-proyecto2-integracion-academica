<?php

declare(strict_types=1);

namespace Tests\Integration\Storage;

use App\Domain\Exception\StorageException;
use App\Infrastructure\Storage\LocalMountArchiveStorage;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class LocalMountArchiveStorageTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'uneg_storage_test_' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0750, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($this->tempDir);
    }

    public function testPutGetExistsDeleteAndHealthCheckOnTemporaryDisk(): void
    {
        $storage = new LocalMountArchiveStorage($this->tempDir);
        self::assertTrue($storage->healthCheck());

        $payload = json_encode([
            'cedula' => 'V-28456789',
            'indice_academico_art34' => 8.5,
            'unidades' => [['codigo' => 'INF-4214', 'nota' => 9]],
        ], JSON_THROW_ON_ERROR);

        $key = 'reportes/2026-I/kardex-V28456789.json';
        $stored = $storage->put($key, $payload, 'application/json');

        self::assertSame($key, $stored->storageKey);
        self::assertSame('application/json', $stored->mimeType);
        self::assertSame(strlen($payload), $stored->sizeBytes);
        self::assertSame(hash('sha256', $payload), $stored->checksumSha256);

        self::assertTrue($storage->exists($key));
        self::assertSame($payload, $storage->get($key));

        $storage->delete($key);
        self::assertFalse($storage->exists($key));
    }

    public function testDetectsDiskTamperingViaSha256VerificationOnRead(): void
    {
        $storage = new LocalMountArchiveStorage($this->tempDir);
        $key = 'snapshots/lote-001.json';
        $original = '{"lote":"lote-001","total":2}';

        $storage->put($key, $original, 'application/json');

        $storedFile = $this->tempDir . DIRECTORY_SEPARATOR . 'snapshots' . DIRECTORY_SEPARATOR . 'lote-001.json';
        self::assertFileExists($storedFile);
        file_put_contents($storedFile, '{"lote":"lote-001","total":999}');

        try {
            $storage->get($key);
            self::fail('Se esperaba StorageException::checksumMismatch al alterar el archivo en disco.');
        } catch (StorageException $exception) {
            self::assertSame('checksum_mismatch', $exception->getReasonCode());
        }
    }

    public function testRejectsBasePathInsidePublicAndReportsUnhealthyForMissingMount(): void
    {
        $missingStorage = new LocalMountArchiveStorage($this->tempDir . DIRECTORY_SEPARATOR . 'nonexistent_mount');
        self::assertFalse($missingStorage->healthCheck());

        $this->expectException(StorageException::class);
        new LocalMountArchiveStorage('/var/www/html/backend/public/archives');
    }
}
