<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Contract\StoredArchive;
use App\Domain\Exception\StorageException;
use JsonException;

/**
 * Default decoupled archive storage driver persisting files on a dedicated mount outside public/.
 */
final class LocalMountArchiveStorage implements ArchiveStorageInterface
{
    public const DRIVER = 'local_mount';
    public const DEFAULT_BASE_PATH = '/mnt/acervo-archivos';

    private readonly string $basePath;

    public function __construct(
        string $basePath = self::DEFAULT_BASE_PATH,
        private readonly ArchiveContentGuard $guard = new ArchiveContentGuard(),
    ) {
        $this->basePath = $this->normalizeAndValidateBasePath($basePath);
    }

    public function put(string $storageKey, string $contents, string $expectedMimeType): StoredArchive
    {
        $metadata = $this->guard->verifyAndBuildMetadata($storageKey, $contents, $expectedMimeType, self::DRIVER);
        $safeKey = $metadata->storageKey;

        $objectPath = $this->objectPath($safeKey);
        $metaPath = $this->metaPath($safeKey);

        $this->ensureDirectoryExists(dirname($objectPath), $safeKey);
        $this->ensureDirectoryExists(dirname($metaPath), $safeKey);
        $this->assertPathInsideBase($objectPath, $safeKey);
        $this->assertPathInsideBase($metaPath, $safeKey);

        $this->writeFileAtomically($objectPath, $contents, $safeKey);

        try {
            $metaPayload = json_encode([
                'storage_key' => $metadata->storageKey,
                'mime_type' => $metadata->mimeType,
                'size_bytes' => $metadata->sizeBytes,
                'checksum_sha256' => $metadata->checksumSha256,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw StorageException::ioFailure(self::DRIVER, $safeKey, 'No se pudo serializar metadatos SHA-256.', $exception);
        }

        $this->writeFileAtomically($metaPath, $metaPayload, $safeKey);

        return $metadata;
    }

    public function get(string $storageKey): string
    {
        $safeKey = $this->guard->assertValidStorageKey($storageKey, self::DRIVER);
        $objectPath = $this->objectPath($safeKey);
        $metaPath = $this->metaPath($safeKey);

        if (!is_file($objectPath) || !is_readable($objectPath)) {
            throw StorageException::ioFailure(self::DRIVER, $safeKey, 'Archivo no encontrado o ilegible en acervo local.');
        }

        $this->assertPathInsideBase($objectPath, $safeKey);

        $contents = @file_get_contents($objectPath);
        if (!is_string($contents)) {
            throw StorageException::ioFailure(self::DRIVER, $safeKey, 'No se pudo leer el archivo desde el acervo local.');
        }

        $meta = $this->readMetadata($metaPath, $safeKey);
        $this->guard->assertChecksumEquals($contents, $meta['checksum_sha256'], self::DRIVER, $safeKey);

        if (isset($meta['mime_type']) && is_string($meta['mime_type']) && $meta['mime_type'] !== '') {
            $this->guard->verifyAndBuildMetadata($safeKey, $contents, $meta['mime_type'], self::DRIVER);
        }

        return $contents;
    }

    public function exists(string $storageKey): bool
    {
        $safeKey = $this->guard->assertValidStorageKey($storageKey, self::DRIVER);
        $objectPath = $this->objectPath($safeKey);

        return is_file($objectPath);
    }

    public function delete(string $storageKey): void
    {
        $safeKey = $this->guard->assertValidStorageKey($storageKey, self::DRIVER);
        $objectPath = $this->objectPath($safeKey);
        $metaPath = $this->metaPath($safeKey);

        if (is_file($objectPath) && !@unlink($objectPath)) {
            throw StorageException::ioFailure(self::DRIVER, $safeKey, 'No se pudo eliminar el archivo del acervo local.');
        }

        if (is_file($metaPath) && !@unlink($metaPath)) {
            throw StorageException::ioFailure(self::DRIVER, $safeKey, 'No se pudo eliminar la metadata de integridad del archivo.');
        }
    }

    public function healthCheck(): bool
    {
        if (!is_dir($this->basePath)) {
            return false;
        }

        return is_readable($this->basePath) && is_writable($this->basePath);
    }

    public function getBasePath(): string
    {
        return $this->basePath;
    }

    private function normalizeAndValidateBasePath(string $basePath): string
    {
        $trimmed = trim($basePath);
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            throw StorageException::invalidConfiguration(self::DRIVER, 'La ruta base de local_mount no puede estar vacía.');
        }

        $normalized = rtrim(str_replace('\\', '/', $trimmed), '/');
        if ($normalized === '') {
            $normalized = '/';
        }

        $isAbsolute = str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:\//', $normalized) === 1;
        if (!$isAbsolute || preg_match('/(^|\/)\.\.(\/|$)/', $normalized) === 1) {
            throw StorageException::invalidConfiguration(self::DRIVER, 'La ruta base de local_mount debe ser una ruta absoluta segura.');
        }

        if (preg_match('#(?:^|/)public(?:/|$)#i', $normalized) === 1) {
            throw StorageException::invalidConfiguration(
                self::DRIVER,
                'El directorio de local_mount debe estar completamente fuera de public/.',
            );
        }

        return $normalized;
    }

    private function objectPath(string $safeKey): string
    {
        return $this->basePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeKey);
    }

    private function metaPath(string $safeKey): string
    {
        return $this->basePath
            . DIRECTORY_SEPARATOR
            . '.archive-meta'
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $safeKey)
            . '.meta.json';
    }

    private function ensureDirectoryExists(string $dir, string $storageKey): void
    {
        if (is_dir($dir)) {
            return;
        }

        if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw StorageException::ioFailure(self::DRIVER, $storageKey, 'No se pudo crear el directorio destino en local_mount.');
        }
    }

    private function assertPathInsideBase(string $targetPath, string $storageKey): void
    {
        $realBase = realpath($this->basePath);
        $realParent = realpath(dirname($targetPath));

        if ($realBase === false || $realParent === false) {
            throw StorageException::ioFailure(self::DRIVER, $storageKey, 'Ruta destino fuera del punto de montaje válido.');
        }

        $normalizedBase = rtrim(str_replace('\\', '/', $realBase), '/');
        $normalizedParent = rtrim(str_replace('\\', '/', $realParent), '/');

        if ($normalizedParent !== $normalizedBase && !str_starts_with($normalizedParent, $normalizedBase . '/')) {
            throw StorageException::ioFailure(self::DRIVER, $storageKey, 'Intento de escape fuera del directorio base del acervo.');
        }
    }

    private function writeFileAtomically(string $targetPath, string $contents, string $storageKey): void
    {
        $tmpPath = $targetPath . '.tmp.' . bin2hex(random_bytes(6));
        $written = @file_put_contents($tmpPath, $contents, LOCK_EX);
        if ($written === false || $written !== strlen($contents)) {
            @unlink($tmpPath);
            throw StorageException::ioFailure(self::DRIVER, $storageKey, 'Error al escribir contenido en archivo temporal.');
        }

        if (!@rename($tmpPath, $targetPath)) {
            @unlink($tmpPath);
            throw StorageException::ioFailure(self::DRIVER, $storageKey, 'Error al promover archivo temporal en local_mount.');
        }
    }

    /**
     * @return array{checksum_sha256: string, mime_type?: string}
     */
    private function readMetadata(string $metaPath, string $storageKey): array
    {
        if (!is_file($metaPath) || !is_readable($metaPath)) {
            throw StorageException::checksumMismatch(self::DRIVER, $storageKey);
        }

        $rawMeta = @file_get_contents($metaPath);
        if (!is_string($rawMeta)) {
            throw StorageException::checksumMismatch(self::DRIVER, $storageKey);
        }

        try {
            $decoded = json_decode($rawMeta, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw StorageException::checksumMismatch(self::DRIVER, $storageKey);
        }

        if (!is_array($decoded) || !isset($decoded['checksum_sha256']) || !is_string($decoded['checksum_sha256'])) {
            throw StorageException::checksumMismatch(self::DRIVER, $storageKey);
        }

        return $decoded;
    }
}
