<?php

declare(strict_types=1);

namespace App\Domain\Contract;

/**
 * Framework-agnostic HTTP response value object returned by external source clients.
 */
final readonly class HttpSourceResponse
{
    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        public int $statusCode,
        public array $headers,
        public string $body,
        public string $contentType,
    ) {
    }
}
