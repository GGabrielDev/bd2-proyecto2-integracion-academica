<?php

declare(strict_types=1);

namespace App\Application\UseCases\Sync;

/**
 * Value object bundling resolved source metadata, base URL, headers, and query flags for sync handlers.
 */
final readonly class SourceSyncTarget
{
    /**
     * @param array<string, mixed> $fuente
     * @param array<string, mixed> $config
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     */
    public function __construct(
        public array $fuente,
        public array $config,
        public string $baseUrl,
        public array $headers,
        public array $query,
    ) {
    }

    public function fuenteId(): int
    {
        return (int) $this->fuente['id'];
    }

    public function endpointUrl(string $endpointKey, string $defaultEndpoint): string
    {
        $endpoints = is_array($this->config['endpoints'] ?? null) ? $this->config['endpoints'] : [];

        return rtrim($this->baseUrl, '/') . (string) ($endpoints[$endpointKey] ?? $defaultEndpoint);
    }
}
