<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Domain\Contract\StoredArchive;
use App\Domain\Exception\StorageException;

/**
 * Shared guard for opaque storage keys, real MIME detection via finfo, and SHA-256 integrity checks.
 */
final class ArchiveContentGuard
{
    private const KEY_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9._\-\/]*$/';
    private const RESERVED_META_DIR = '.archive-meta';

    private const ALLOWED_MIME_TYPES = [
        'application/json',
        'application/xml',
        'text/xml',
        'text/csv',
        'text/html',
        'text/plain',
        'application/pdf',
        'image/png',
        'image/jpeg',
    ];

    public function generateOpaqueKey(string $prefix, string $extension): string
    {
        $cleanPrefix = trim($prefix, "/ \t\n\r\0\x0B");
        $cleanExt = ltrim(strtolower(trim($extension)), '.');

        if ($cleanPrefix === '' || $cleanExt === '' || preg_match('/^[a-z0-9]{1,16}$/', $cleanExt) !== 1) {
            throw StorageException::ioFailure('guard', $prefix, 'Prefijo o extensión inválida para generar clave opaca.');
        }

        $key = sprintf('%s/%s.%s', $cleanPrefix, bin2hex(random_bytes(16)), $cleanExt);

        return $this->assertValidStorageKey($key, 'guard');
    }

    /**
     * Validates that a logical storage key is relative, opaque, free of traversal, and outside public/.
     *
     * @throws StorageException
     */
    public function assertValidStorageKey(string $storageKey, string $driver): string
    {
        if (
            $storageKey === ''
            || str_contains($storageKey, "\0")
            || str_contains($storageKey, '\\')
            || str_contains($storageKey, '://')
            || str_starts_with($storageKey, '/')
            || str_ends_with($storageKey, '/')
            || str_contains($storageKey, '//')
            || preg_match('/^[A-Za-z]:/', $storageKey) === 1
            || preg_match(self::KEY_PATTERN, $storageKey) !== 1
        ) {
            throw StorageException::ioFailure($driver, $storageKey, 'Clave de almacenamiento inválida o insegura.');
        }

        $segments = explode('/', $storageKey);
        foreach ($segments as $index => $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw StorageException::ioFailure($driver, $storageKey, 'Se detectó un segmento de ruta prohibido en storage_key.');
            }
            if ($index === 0 && (strtolower($segment) === 'public' || $segment === self::RESERVED_META_DIR)) {
                throw StorageException::ioFailure($driver, $storageKey, 'El prefijo de storage_key no puede apuntar a public/ ni metadatos reservados.');
            }
        }

        return $storageKey;
    }

    /**
     * Verifies contents against expected MIME using finfo_open(FILEINFO_MIME_TYPE) and computes SHA-256 metadata.
     *
     * @throws StorageException
     */
    public function verifyAndBuildMetadata(
        string $storageKey,
        string $contents,
        string $expectedMimeType,
        string $driver,
    ): StoredArchive {
        $safeKey = $this->assertValidStorageKey($storageKey, $driver);

        if ($contents === '') {
            throw StorageException::ioFailure($driver, $safeKey, 'No se permite archivar contenido vacío.');
        }

        $normalizedExpected = $this->normalizeMimeType($expectedMimeType);
        if (!in_array($normalizedExpected, self::ALLOWED_MIME_TYPES, true)) {
            throw StorageException::ioFailure(
                $driver,
                $safeKey,
                sprintf('Tipo MIME esperado no permitido: "%s".', $normalizedExpected),
            );
        }

        $detectedMime = $this->detectRealMimeType($contents, $driver, $safeKey);
        if (!$this->mimeTypesMatch($normalizedExpected, $detectedMime, $contents)) {
            throw StorageException::ioFailure(
                $driver,
                $safeKey,
                sprintf('MIME real (%s) no coincide con el esperado (%s).', $detectedMime, $normalizedExpected),
            );
        }

        return new StoredArchive(
            storageKey: $safeKey,
            mimeType: $normalizedExpected,
            sizeBytes: strlen($contents),
            checksumSha256: hash('sha256', $contents),
        );
    }

    /**
     * Validates SHA-256 digest using constant-time comparison.
     *
     * @throws StorageException
     */
    public function assertChecksumEquals(
        string $contents,
        string $expectedSha256,
        string $driver,
        string $storageKey,
    ): void {
        $normalizedExpected = strtolower(trim($expectedSha256));
        if (preg_match('/^[a-f0-9]{64}$/', $normalizedExpected) !== 1) {
            throw StorageException::checksumMismatch($driver, $storageKey);
        }

        $actualSha256 = hash('sha256', $contents);
        if (!hash_equals($normalizedExpected, $actualSha256)) {
            throw StorageException::checksumMismatch($driver, $storageKey);
        }
    }

    /**
     * Validates an HTTP/HTTPS endpoint URL and rejects embedded credentials.
     *
     * @throws StorageException
     */
    public function assertValidHttpUrl(string $url, string $driver, string $label): string
    {
        $trimmed = rtrim(trim($url), '/');
        $parts = parse_url($trimmed);

        if (
            $trimmed === ''
            || $parts === false
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw StorageException::invalidConfiguration(
                $driver,
                sprintf('URL de %s inválida o con credenciales embebidas.', $label),
            );
        }

        return $trimmed;
    }

    private function detectRealMimeType(string $contents, string $driver, string $storageKey): string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            throw StorageException::ioFailure($driver, $storageKey, 'No se pudo inicializar fileinfo (finfo_open).');
        }

        $detected = finfo_buffer($finfo, $contents);
        if (!is_string($detected) || $detected === '') {
            throw StorageException::ioFailure($driver, $storageKey, 'No se pudo determinar el tipo MIME real mediante finfo.');
        }

        return $this->normalizeMimeType($detected);
    }

    private function normalizeMimeType(string $mimeType): string
    {
        $base = explode(';', $mimeType, 2)[0];

        return strtolower(trim($base));
    }

    private function mimeTypesMatch(string $expected, string $detected, string $contents): bool
    {
        if ($expected === $detected) {
            if ($expected === 'application/json') {
                return json_validate($contents);
            }

            return true;
        }

        $xmlMimes = ['application/xml', 'text/xml'];
        if (in_array($expected, $xmlMimes, true) && in_array($detected, $xmlMimes, true)) {
            return true;
        }

        if ($expected === 'application/json' && $detected === 'text/plain') {
            return json_validate($contents);
        }

        if ($expected === 'text/csv' && $detected === 'text/plain') {
            return true;
        }

        return false;
    }
}
