<?php

declare(strict_types=1);

namespace App\Domain\Contract;

/**
 * Metadata returned after storing an object in the decoupled archive storage.
 */
final readonly class StoredArchive
{
    public function __construct(
        public string $storageKey,
        public string $mimeType,
        public int $sizeBytes,
        public string $checksumSha256,
    ) {
    }
}
