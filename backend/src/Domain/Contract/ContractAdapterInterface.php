<?php

declare(strict_types=1);

namespace App\Domain\Contract;

use App\Domain\Exception\AdaptationException;

/**
 * Contract for adapters translating heterogeneous external payloads into canonical UNEG DTOs.
 */
interface ContractAdapterInterface
{
    public function supports(string $sourceCode, string $contractVersion = ''): bool;

    /**
     * @param array<string, mixed>|string $rawPayload Decoded JSON array or raw JSON/XML string.
     *
     * @throws AdaptationException When mandatory fields are missing or structure is unrecoverable.
     */
    public function adapt(array|string $rawPayload, string $contractVersion = ''): AdaptationResult;
}
