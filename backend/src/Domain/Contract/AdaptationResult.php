<?php

declare(strict_types=1);

namespace App\Domain\Contract;

/**
 * Result produced by adapting an external payload into the canonical UNEG model.
 */
final readonly class AdaptationResult
{
    /**
     * @param array<string, mixed> $canonicalData
     * @param list<string> $warnings
     * @param list<string> $unexpectedKeys
     * @param array<string, mixed> $preservedInExt
     */
    public function __construct(
        public string $sourceVersion,
        public array $canonicalData,
        public array $warnings = [],
        public array $unexpectedKeys = [],
        public array $preservedInExt = [],
    ) {
    }

    public function hasWarnings(): bool
    {
        return $this->warnings !== [] || $this->unexpectedKeys !== [];
    }
}
