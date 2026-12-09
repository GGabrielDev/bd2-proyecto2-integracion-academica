<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use Throwable;

/**
 * Thrown when decoupled archive storage operations or configuration checks fail.
 */
final class StorageException extends DomainException
{
    public static function checksumMismatch(string $driver, string $storageKey): self
    {
        return new self(
            message: sprintf('Fallo de integridad SHA-256 en almacenamiento (%s) para clave %s.', $driver, $storageKey),
            reasonCode: 'checksum_mismatch',
            details: [
                'driver' => $driver,
                'storage_key' => $storageKey,
                'reason' => 'checksum_mismatch',
            ],
        );
    }

    public static function invalidConfiguration(string $driver, string $reason): self
    {
        return new self(
            message: sprintf('Configuración inválida para almacenamiento %s: %s', $driver, $reason),
            reasonCode: 'invalid_storage_config',
            details: [
                'driver' => $driver,
                'reason' => 'invalid_storage_config',
            ],
        );
    }

    public static function ioFailure(string $driver, string $storageKey, string $internalDetail, ?Throwable $previous = null): self
    {
        return new self(
            message: sprintf('Error de E/S en almacenamiento %s para %s: %s', $driver, $storageKey, $internalDetail),
            reasonCode: 'storage_io_failure',
            details: [
                'driver' => $driver,
                'reason' => 'storage_io_failure',
            ],
            previous: $previous,
        );
    }

    public function getHttpStatusHint(): int
    {
        return 500;
    }
}
