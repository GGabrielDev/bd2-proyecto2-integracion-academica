<?php

declare(strict_types=1);

namespace App\Domain\Contract;

use App\Domain\Exception\StorageException;

/**
 * Decoupled archive storage contract for batch snapshots and generated reports.
 */
interface ArchiveStorageInterface
{
    /**
     * @throws StorageException When MIME verification or storage write fails.
     */
    public function put(string $storageKey, string $contents, string $expectedMimeType): StoredArchive;

    /**
     * @throws StorageException When the archive is missing or fails integrity verification.
     */
    public function get(string $storageKey): string;

    public function exists(string $storageKey): bool;

    /**
     * @throws StorageException When deletion fails.
     */
    public function delete(string $storageKey): void;

    public function healthCheck(): bool;
}
