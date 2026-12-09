<?php

declare(strict_types=1);

namespace Tests\Unit\Storage;

use App\Domain\Exception\StorageException;
use App\Infrastructure\Storage\ArchiveContentGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArchiveContentGuardTest extends TestCase
{
    public function testGeneratesAndValidatesOpaqueKeysOutsidePublicDirectory(): void
    {
        $guard = new ArchiveContentGuard();

        $opaqueKey = $guard->generateOpaqueKey('snapshots/lotes', 'json');
        self::assertMatchesRegularExpression('#^snapshots/lotes/[a-f0-9]{32}\.json$#', $opaqueKey);
        self::assertSame($opaqueKey, $guard->assertValidStorageKey($opaqueKey, 'local_mount'));
        self::assertSame('reportes/2026/kardex-V28456789.xml', $guard->assertValidStorageKey('reportes/2026/kardex-V28456789.xml', 'local_mount'));
    }

    #[DataProvider('unsafeStorageKeyProvider')]
    public function testRejectsUnsafeOrPublicStorageKeys(string $unsafeKey): void
    {
        $guard = new ArchiveContentGuard();

        $this->expectException(StorageException::class);
        $guard->assertValidStorageKey($unsafeKey, 'local_mount');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeStorageKeyProvider(): array
    {
        return [
            'empty' => [''],
            'path traversal parent' => ['../etc/passwd'],
            'nested path traversal' => ['snapshots/../../secret.json'],
            'leading unix slash' => ['/var/www/secret.json'],
            'windows drive path' => ['C:\\acervo\\secret.json'],
            'backslash traversal' => ['snapshots\\..\\secret.json'],
            'null byte' => ["snapshots/file.json\0.txt"],
            'public directory prefix' => ['public/kardex.json'],
            'reserved archive meta prefix' => ['.archive-meta/tamper.json'],
            'uri scheme' => ['file:///etc/passwd'],
        ];
    }

    public function testVerifiesRealMimeWithFinfoAndComputesSha256(): void
    {
        $guard = new ArchiveContentGuard();

        $jsonPayload = '{"cedula":"V-28456789","indice_academico":8.5}';
        $jsonArchive = $guard->verifyAndBuildMetadata('snapshots/kardex.json', $jsonPayload, 'application/json', 'local_mount');
        self::assertSame('application/json', $jsonArchive->mimeType);
        self::assertSame(strlen($jsonPayload), $jsonArchive->sizeBytes);
        self::assertSame(hash('sha256', $jsonPayload), $jsonArchive->checksumSha256);

        $xmlPayload = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<actaAcademica><notaDefinitiva>8</notaDefinitiva></actaAcademica>";
        $xmlArchive = $guard->verifyAndBuildMetadata('actas/acta.xml', $xmlPayload, 'application/xml', 'local_mount');
        self::assertSame('application/xml', $xmlArchive->mimeType);
        self::assertSame(hash('sha256', $xmlPayload), $xmlArchive->checksumSha256);
    }

    #[DataProvider('spoofedMimePayloadProvider')]
    public function testRejectsSpoofedOrMismatchedMimeUsingFinfo(string $contents, string $claimedMime): void
    {
        $guard = new ArchiveContentGuard();

        $this->expectException(StorageException::class);
        $guard->verifyAndBuildMetadata('snapshots/malicioso.dat', $contents, $claimedMime, 'local_mount');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function spoofedMimePayloadProvider(): array
    {
        return [
            'php script claiming json' => ['<?php system("id");', 'application/json'],
            'windows executable claiming csv' => ["MZ\x90\x00\x03\x00\x00\x00", 'text/csv'],
            'html claiming json' => ['<!DOCTYPE html><html><body>XSS</body></html>', 'application/json'],
            'xml claiming json' => ["<?xml version=\"1.0\"?><root><a/></root>", 'application/json'],
            'empty payload' => ['', 'application/json'],
        ];
    }

    public function testVerifiesSha256IntegrityAndThrowsOnChecksumMismatch(): void
    {
        $guard = new ArchiveContentGuard();
        $contents = '{"lote":"ok","integrados":4}';
        $expectedSha = hash('sha256', $contents);

        $guard->assertChecksumEquals($contents, $expectedSha, 'local_mount', 'snapshots/lote.json');

        try {
            $guard->assertChecksumEquals($contents . ' ', $expectedSha, 'local_mount', 'snapshots/lote.json');
            self::fail('Se esperaba StorageException por mismatch de SHA-256.');
        } catch (StorageException $exception) {
            self::assertSame('checksum_mismatch', $exception->getReasonCode());
        }
    }
}
